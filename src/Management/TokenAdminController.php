<?php

declare(strict_types=1);

namespace App\Management;

use App\I18n\Translator;
use App\Repositories\AuditLogRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Throwable;

final class TokenAdminController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ManagementTokenStore $tokens,
        private readonly Twig $twig,
        private readonly Translator $translator,
    ) {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->render($response);
    }

    public function issue(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $name = $body['name'] ?? null;
        $days = filter_var($body['days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
        $mode = $body['access'] ?? null;
        $scopes = $body['scopes'] ?? [];
        if (!is_array($scopes) || !array_is_list($scopes) || array_filter($scopes, 'is_string') !== $scopes) {
            return $this->invalid($response);
        }
        try {
            $ids = $this->parseIds($mode, $body['server_ids'] ?? '');
            $websiteIds = $this->parseIds($body['website_access'] ?? 'all', $body['website_ids'] ?? '');
        } catch (InvalidArgumentException) {
            return $this->invalid($response);
        }
        if (!is_string($name) || !is_int($days)) {
            return $this->invalid($response);
        }

        $this->pdo->beginTransaction();
        try {
            $credential = $this->tokens->issue($this->owner(), $name, $scopes, $ids, new DateTimeImmutable('+' . $days . ' days'), $websiteIds);
            $this->audit('management_token.issue', $credential['id']);
            $this->pdo->commit();
        } catch (InvalidArgumentException) {
            $this->pdo->rollBack();
            return $this->invalid($response);
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }

        return $this->render($response, $credential['token']);
    }

    public function revoke(ServerRequestInterface $request, ResponseInterface $response, string $rawId): ResponseInterface
    {
        $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return $this->invalid($response);
        }
        $this->pdo->beginTransaction();
        try {
            if ($this->tokens->revoke($id, $this->owner())) {
                $this->audit('management_token.revoke', $id);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
        return $response->withStatus(303)->withHeader('Location', '/admin/api-tokens')->withHeader('Cache-Control', 'no-store');
    }

    /** @return list<int>|null */
    private function parseIds(mixed $mode, mixed $raw): ?array
    {
        if ($mode === 'all') {
            return null;
        }
        if ($mode !== 'selected' || !is_string($raw) || preg_match('/^\s*[1-9][0-9]*(?:\s*,\s*[1-9][0-9]*)*\s*$/D', $raw) !== 1) {
            throw new InvalidArgumentException('Invalid resource selection.');
        }
        $ids = [];
        foreach (explode(',', $raw) as $rawId) {
            $id = filter_var(trim($rawId), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new InvalidArgumentException('Invalid resource ID.');
            }
            $ids[] = $id;
        }
        return array_values(array_unique($ids));
    }

    private function owner(): int
    {
        return (int) ($_SESSION['user_id'] ?? 0);
    }

    private function audit(string $action, int $id): void
    {
        (new AuditLogRepository($this->pdo))->append(
            $this->owner(),
            (string) ($_SESSION['username'] ?? ''),
            'admin',
            $action,
            'management_token',
            (string) $id,
            null,
            $action,
            []
        );
    }

    private function invalid(ResponseInterface $response): ResponseInterface
    {
        return $this->render($response->withStatus(400), null, true);
    }

    private function render(ResponseInterface $response, ?string $credential = null, bool $invalid = false): ResponseInterface
    {
        return $this->twig->render($response->withHeader('Cache-Control', 'no-store'), 'admin/api-tokens.twig', [
            'title' => $this->translator->trans('management.title'),
            'scopes' => ManagementTokenStore::SCOPES,
            'tokens' => $this->tokens->listForOwner($this->owner()),
            'credential' => $credential,
            'invalid' => $invalid,
        ]);
    }
}
