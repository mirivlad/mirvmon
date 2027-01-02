<?php

declare(strict_types=1);

namespace App\Database;

use Closure;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

final class TimescaleDbExtensionUpgrader
{
    /** @var Closure(): PDO */
    private readonly Closure $connect;

    /**
     * @param Closure(): PDO $connect
     */
    public function __construct(
        Closure $connect,
        private readonly int $lockTimeoutMs = 60000,
        private readonly int $statementTimeoutMs = 900000,
        private readonly TimescaleDbExtensionUpgradePolicy $policy = new TimescaleDbExtensionUpgradePolicy(),
    ) {
        if ($lockTimeoutMs < 100 || $statementTimeoutMs < 1000) {
            throw new InvalidArgumentException('TimescaleDB upgrade timeouts are too small.');
        }

        $this->connect = $connect;
    }

    public static function fromEnvironment(): self
    {
        $lockTimeoutMs = self::millisecondsFromEnvironment(
            'TIMESCALEDB_UPGRADE_LOCK_TIMEOUT_MS',
            60000,
            100,
            3600000
        );
        $statementTimeoutMs = self::millisecondsFromEnvironment(
            'TIMESCALEDB_UPGRADE_STATEMENT_TIMEOUT_MS',
            900000,
            1000,
            86400000
        );
        $connectionOptions = sprintf(
            '-c lock_timeout=%d -c statement_timeout=%d',
            $lockTimeoutMs,
            $statementTimeoutMs
        );

        return new self(
            static fn (): PDO => ConnectionFactory::fromEnvironment($connectionOptions),
            $lockTimeoutMs,
            $statementTimeoutMs
        );
    }

    public function upgrade(): string
    {
        $inspection = ($this->connect)();
        try {
            $state = $this->inspect($inspection);
        } catch (TimescaleDbExtensionUpgradeException $exception) {
            throw $exception;
        } catch (PDOException $exception) {
            throw new TimescaleDbExtensionUpgradeException(sprintf(
                'could not inspect TimescaleDB extension state (SQLSTATE %s): %s',
                self::sqlState($exception),
                self::sanitize($exception->getMessage())
            ));
        } finally {
            unset($inspection);
        }

        $decision = $this->policy->decide(
            $state['postgresMajorVersion'],
            $state['installedVersion'],
            $state['availableDefaultVersion'],
            $state['currentRole'],
            $state['extensionOwner'],
            $state['canAlterExtension'],
            $state['updatePathExists']
        );

        if ($decision['action'] === TimescaleDbExtensionUpgradePolicy::ACTION_INSTALL_BY_MIGRATION) {
            return sprintf(
                'TimescaleDB extension is not installed yet; migrations will create %s.',
                $decision['targetVersion']
            );
        }

        if ($decision['action'] === TimescaleDbExtensionUpgradePolicy::ACTION_UP_TO_DATE) {
            return sprintf(
                'TimescaleDB extension %s is already current; no update required.',
                $decision['targetVersion']
            );
        }

        return $this->applyUpdate(
            (string) $decision['installedVersion'],
            $decision['targetVersion'],
            $state['currentRole'],
            $state['extensionOwner']
        );
    }

    /**
     * @return array{
     *     postgresMajorVersion: int,
     *     installedVersion: ?string,
     *     availableDefaultVersion: ?string,
     *     currentRole: string,
     *     extensionOwner: string,
     *     canAlterExtension: bool,
     *     updatePathExists: bool
     * }
     */
    private function inspect(PDO $pdo): array
    {
        $role = $pdo->query(
            "SELECT current_user::text AS current_role,
                    current_setting('is_superuser') AS is_superuser,
                    current_setting('server_version_num') AS server_version_num"
        )?->fetch(PDO::FETCH_ASSOC);
        if (!is_array($role)) {
            throw new TimescaleDbExtensionUpgradeException(
                'could not determine the current database role for the TimescaleDB upgrade.'
            );
        }
        $currentRole = (string) $role['current_role'];
        $isSuperuser = (string) $role['is_superuser'] === 'on';
        $serverVersionNumber = filter_var(
            trim((string) ($role['server_version_num'] ?? '')),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($serverVersionNumber === false) {
            throw new TimescaleDbExtensionUpgradeException(
                'could not determine the PostgreSQL server major version for the TimescaleDB '
                . 'upgrade.'
            );
        }
        $postgresMajorVersion = intdiv((int) $serverVersionNumber, 10000);

        $extension = $pdo->query(
            "SELECT e.extversion,
                    pg_get_userbyid(e.extowner) AS extension_owner,
                    pg_has_role(current_user, e.extowner, 'USAGE') AS can_use_owner_role
             FROM pg_extension e
             WHERE e.extname = 'timescaledb'"
        )?->fetch(PDO::FETCH_ASSOC);
        $available = $pdo->query(
            "SELECT default_version
             FROM pg_available_extensions
             WHERE name = 'timescaledb'"
        )?->fetch(PDO::FETCH_ASSOC);
        $availableDefaultVersion = is_array($available)
            ? (string) $available['default_version']
            : null;

        if (!is_array($extension)) {
            return [
                'postgresMajorVersion' => $postgresMajorVersion,
                'installedVersion' => null,
                'availableDefaultVersion' => $availableDefaultVersion,
                'currentRole' => $currentRole,
                'extensionOwner' => '',
                'canAlterExtension' => $isSuperuser,
                'updatePathExists' => false,
            ];
        }

        $installedVersion = (string) $extension['extversion'];
        $extensionOwner = (string) $extension['extension_owner'];
        $canAlterExtension = $isSuperuser
            || self::postgresBool($extension['can_use_owner_role'] ?? false);
        $updatePathExists = false;

        if (
            $availableDefaultVersion !== null
            && trim($availableDefaultVersion) !== ''
            && trim($installedVersion) !== trim($availableDefaultVersion)
        ) {
            $statement = $pdo->prepare(
                "SELECT path
                 FROM pg_extension_update_paths('timescaledb')
                 WHERE source = :source AND target = :target
                 LIMIT 1"
            );
            $statement->execute([
                ':source' => $installedVersion,
                ':target' => trim($availableDefaultVersion),
            ]);
            $path = $statement->fetchColumn();
            $updatePathExists = is_string($path) && $path !== '';
        }

        return [
            'postgresMajorVersion' => $postgresMajorVersion,
            'installedVersion' => $installedVersion,
            'availableDefaultVersion' => $availableDefaultVersion,
            'currentRole' => $currentRole,
            'extensionOwner' => $extensionOwner,
            'canAlterExtension' => $canAlterExtension,
            'updatePathExists' => $updatePathExists,
        ];
    }

    private function applyUpdate(
        string $installedVersion,
        string $targetVersion,
        string $currentRole,
        string $extensionOwner
    ): string {
        // ALTER EXTENSION must be the first SQL command in a fresh session.
        // lock_timeout and statement_timeout are supplied through libpq startup
        // options (DSN) so no SET/SELECT command loads the old extension first.
        try {
            $session = ($this->connect)();
        } catch (PDOException $exception) {
            throw TimescaleDbExtensionUpgradeDiagnostics::connectionFailure(
                self::sqlState($exception),
                self::sanitize($exception->getMessage())
            );
        }

        $phase = 'alter';
        try {
            $session->exec(
                'ALTER EXTENSION timescaledb UPDATE TO ' . $session->quote($targetVersion)
            );
            $phase = 'verify';
            $actual = $session->query(
                "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb'"
            )?->fetchColumn();
            if ($actual !== $targetVersion) {
                throw TimescaleDbExtensionUpgradeDiagnostics::verificationFailure(
                    $targetVersion,
                    is_string($actual) && $actual !== '' ? $actual : null,
                    null,
                    ''
                );
            }

            return sprintf(
                'Updated TimescaleDB extension %s -> %s.',
                $installedVersion,
                $targetVersion
            );
        } catch (TimescaleDbExtensionUpgradeException $exception) {
            throw $exception;
        } catch (PDOException $exception) {
            $observedVersion = $this->observeInstalledVersion();
            if ($phase === 'verify') {
                throw TimescaleDbExtensionUpgradeDiagnostics::verificationFailure(
                    $targetVersion,
                    $observedVersion,
                    self::sqlState($exception),
                    self::sanitize($exception->getMessage())
                );
            }

            throw TimescaleDbExtensionUpgradeDiagnostics::alterFailure(
                self::sqlState($exception),
                self::sanitize($exception->getMessage()),
                $installedVersion,
                $targetVersion,
                $currentRole,
                $extensionOwner,
                $observedVersion
            );
        }
    }

    private function observeInstalledVersion(): ?string
    {
        try {
            $pdo = ($this->connect)();
            $version = $pdo->query(
                "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb'"
            )?->fetchColumn();

            return is_string($version) && $version !== '' ? $version : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function millisecondsFromEnvironment(
        string $name,
        int $default,
        int $minimum,
        int $maximum
    ): int {
        $raw = getenv($name);
        if ($raw === false || trim($raw) === '') {
            return $default;
        }

        $value = filter_var(trim($raw), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum, 'max_range' => $maximum],
        ]);
        if ($value === false) {
            throw new TimescaleDbExtensionUpgradeException(sprintf(
                '%s must be an integer between %d and %d.',
                $name,
                $minimum,
                $maximum
            ));
        }

        return (int) $value;
    }

    private static function postgresBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private static function sqlState(PDOException $exception): string
    {
        $code = (string) $exception->getCode();

        return $code !== '' ? $code : 'HY000';
    }

    private static function sanitize(string $message): string
    {
        $singleLine = preg_replace('/\s+/', ' ', trim($message));

        return substr($singleLine ?? trim($message), 0, 500);
    }
}
