<?php

declare(strict_types=1);

namespace App\Database;

final class TimescaleDbExtensionUpgradePolicy
{
    public const ACTION_UP_TO_DATE = 'up_to_date';
    public const ACTION_INSTALL_BY_MIGRATION = 'install_by_migration';
    public const ACTION_UPDATE = 'update';

    /**
     * @return array{action: string, installedVersion: ?string, targetVersion: string}
     */
    public function decide(
        ?string $installedVersion,
        ?string $availableDefaultVersion,
        string $currentRole,
        string $extensionOwner,
        bool $canAlterExtension,
        bool $updatePathExists
    ): array {
        if ($availableDefaultVersion === null || trim($availableDefaultVersion) === '') {
            throw new TimescaleDbExtensionUpgradeException(
                'TimescaleDB extension is not available on this PostgreSQL server. '
                . 'Use the pinned official TimescaleDB 2.28.5-pg17 database image for Compose, '
                . 'or install the matching TimescaleDB extension on the external database.'
            );
        }

        $targetVersion = self::validateVersion($availableDefaultVersion, 'available default');
        if ($installedVersion === null || trim($installedVersion) === '') {
            return [
                'action' => self::ACTION_INSTALL_BY_MIGRATION,
                'installedVersion' => null,
                'targetVersion' => $targetVersion,
            ];
        }

        $installed = self::validateVersion($installedVersion, 'installed');
        if ($installed === $targetVersion) {
            return [
                'action' => self::ACTION_UP_TO_DATE,
                'installedVersion' => $installed,
                'targetVersion' => $targetVersion,
            ];
        }

        if (version_compare($installed, $targetVersion, '>')) {
            throw new TimescaleDbExtensionUpgradeException(sprintf(
                'installed TimescaleDB extension %s is newer than the version supported by this '
                . 'database image (%s); downgrade is not supported and the volume was not modified. '
                . 'Deploy a database image that provides TimescaleDB %s or newer, or restore a '
                . 'compatible backup.',
                $installed,
                $targetVersion,
                $installed
            ));
        }

        if (!$updatePathExists) {
            throw new TimescaleDbExtensionUpgradeException(sprintf(
                'no supported TimescaleDB extension update path from %s to %s is available in this '
                . 'database image. Restore a compatible backup or upgrade through a database image '
                . 'that provides an update path; do not edit pg_extension or delete the volume '
                . 'manually.',
                $installed,
                $targetVersion
            ));
        }

        if (!$canAlterExtension) {
            throw new TimescaleDbExtensionUpgradeException(sprintf(
                'database role "%s" cannot update extension "timescaledb" (extension owner: "%s"): '
                . 'the role must own the extension or be a superuser. Run ALTER EXTENSION '
                . 'timescaledb UPDATE in a fresh session as the extension owner or a superuser, '
                . 'or connect the application with the extension-owning role from the supported '
                . 'Compose setup, then restart. No changes were applied.',
                $currentRole,
                $extensionOwner
            ));
        }

        return [
            'action' => self::ACTION_UPDATE,
            'installedVersion' => $installed,
            'targetVersion' => $targetVersion,
        ];
    }

    private static function validateVersion(string $version, string $label): string
    {
        $trimmed = trim($version);
        if (preg_match('/^[0-9]+(?:\.[0-9]+){1,3}$/', $trimmed) !== 1) {
            throw new TimescaleDbExtensionUpgradeException(sprintf(
                'unrecognized %s TimescaleDB extension version "%s"; refusing to update '
                . 'automatically. Check the extension catalog and use the pinned official '
                . 'database image.',
                $label,
                $trimmed
            ));
        }

        return $trimmed;
    }
}
