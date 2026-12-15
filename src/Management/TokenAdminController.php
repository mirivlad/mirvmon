<?php

declare(strict_types=1);

namespace App\Management;

use App\I18n\Translator;
use App\Repositories\AuditLogRepository;
use App\Services\PublicUrlResolver;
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
        private readonly PublicUrlResolver $urlResolver,
    ) {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->render($request, $response);
    }

    public function issue(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $name = $body['name'] ?? null;
        $days = filter_var($body['days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 365]]);
        $mode = $body['access'] ?? null;
        $scopes = $body['scopes'] ?? [];
        if (!is_array($scopes) || !array_is_list($scopes) || array_filter($scopes, 'is_string') !== $scopes) {
            return $this->invalid($request, $response);
        }
        try {
            $ids = $this->parseIds($mode, $body['server_ids'] ?? '');
            $websiteIds = $this->parseIds($body['website_access'] ?? 'all', $body['website_ids'] ?? '');
        } catch (InvalidArgumentException) {
            return $this->invalid($request, $response);
        }
        if (!is_string($name) || !is_int($days)) {
            return $this->invalid($request, $response);
        }

        $this->pdo->beginTransaction();
        try {
            $credential = $this->tokens->issue($this->owner(), $name, $scopes, $ids, $days === 0 ? null : new DateTimeImmutable('+' . $days . ' days'), $websiteIds);
            $this->audit('management_token.issue', $credential['id']);
            $this->pdo->commit();
        } catch (InvalidArgumentException) {
            $this->pdo->rollBack();
            return $this->invalid($request, $response);
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }

        return $this->render($request, $response, $credential['token']);
    }

    public function reveal(ServerRequestInterface $request, ResponseInterface $response, string $rawId): ResponseInterface
    {
        $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($id === false) {
            return $this->render($request, $response->withStatus(404), revealUnavailable: true);
        }
        $credential = $this->tokens->reveal($id,$this->owner());
        if ($credential === null) {
            return $this->render($request, $response->withStatus(404), revealUnavailable: true);
        }
        $this->audit('management_token.reveal',$id);
        return $this->render($request,$response,$credential);
    }

    public function revoke(ServerRequestInterface $request, ResponseInterface $response, string $rawId): ResponseInterface
    {
        $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return $this->invalid($request, $response);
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

    private function invalid(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->render($request, $response->withStatus(400), null, true);
    }

    private function render(ServerRequestInterface $request, ResponseInterface $response, ?string $credential = null, bool $invalid = false, bool $revealUnavailable = false): ResponseInterface
    {
        $endpoint = $this->urlResolver->resolve($request).'/mcp';
        $body = $request->getParsedBody();
        $body = $invalid && is_array($body) ? $body : [];
        $formValues = array_intersect_key(array_filter($body,'is_string'),
            array_flip(['name','days','access','server_ids','website_access','website_ids']));
        $formValues['scopes'] = isset($body['scopes']) && is_array($body['scopes'])
            ? array_values(array_filter($body['scopes'],'is_string')) : ($invalid ? [] : ['servers:read']);
        return $this->twig->render($response->withHeader('Cache-Control', 'no-store'), 'admin/api-tokens.twig', [
            'title' => $this->translator->trans('management.title'),
            'scopes' => ManagementTokenStore::SCOPES,
            'tokens' => $this->tokens->listForOwner($this->owner()),
            'credential' => $credential,
            'invalid' => $invalid,
            'reveal_unavailable' => $revealUnavailable,
            'mcp_endpoint' => $endpoint,
            'mcp_example' => json_encode(['mcpServers'=>['mirvmon'=>[
                'url'=>$endpoint,'headers'=>['Authorization'=>'Bearer YOUR_MIRVMON_TOKEN']]]],
                JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
            'form_values' => $formValues,
        ]);
    }
}
