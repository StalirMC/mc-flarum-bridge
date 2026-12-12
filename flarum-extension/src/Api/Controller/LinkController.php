<?php

namespace Stalir\McBridge\Api\Controller;

use Carbon\Carbon;
use Flarum\Http\RequestUtil;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Exception\NotAuthenticatedException;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Stalir\McBridge\Model\McBindCode;
use Stalir\McBridge\Model\McBinding;
use Stalir\McBridge\Model\McOutboxMessage;
use Stalir\McBridge\Service\BridgeMessages;

/**
 * POST   /api/mc-bridge/link   { "code": "ABCD2345" }   link a game account
 * DELETE /api/mc-bridge/link                            remove the link
 *
 * Both require a logged-in Flarum account; the code proves ownership of the
 * Minecraft account.
 */
class LinkController extends AbstractBridgeController
{
    public function __construct(
        SettingsRepositoryInterface $settings,
        CacheRepository $cache,
        BridgeMessages $messages,
        protected ConnectionInterface $db
    ) {
        parent::__construct($settings, $cache, $messages);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);

        // Answer with this extension's own error shape rather than letting
        // assertRegistered() bubble up Flarum's JSON:API error envelope, which
        // would make a single endpoint reply in a different format.
        try {
            $actor->assertRegistered();
        } catch (NotAuthenticatedException) {
            return $this->fail('link_login_required', 401);
        }

        return strtoupper($request->getMethod()) === 'DELETE'
            ? $this->unlink($actor)
            : $this->link($request, $actor);
    }

    private function link(ServerRequestInterface $request, $actor): ResponseInterface
    {
        $body = $this->body($request);
        $code = $body['code'] ?? null;

        if (! is_string($code) || trim($code) === '') {
            return $this->fail('link_code_required', 422);
        }

        $code = strtoupper(trim($code));

        if (! preg_match('/^[A-Z0-9]{8}$/', $code)) {
            return $this->fail('link_code_malformed', 422);
        }

        $result = $this->db->transaction(function () use ($code, $actor): array {
            /** @var McBindCode|null $record */
            $record = McBindCode::where('code', $code)->lockForUpdate()->first();

            if (! $record) {
                return ['error' => 'link_code_unknown', 'status' => 404];
            }

            if ($record->used_at !== null) {
                return ['error' => 'link_code_used', 'status' => 409];
            }

            if ($record->expires_at === null || $record->expires_at->isPast()) {
                return ['error' => 'link_code_expired', 'status' => 410];
            }

            $existingForUser = McBinding::where('user_id', $actor->id)->lockForUpdate()->first();

            if ($existingForUser && $existingForUser->player_uuid !== $record->player_uuid) {
                return [
                    'error' => 'link_user_already_bound',
                    'status' => 409,
                    'replace' => ['player' => (string) $existingForUser->player_name],
                ];
            }

            $existingForPlayer = McBinding::where('player_uuid', $record->player_uuid)->lockForUpdate()->first();

            if ($existingForPlayer && (int) $existingForPlayer->user_id !== (int) $actor->id) {
                return ['error' => 'link_player_already_bound', 'status' => 409];
            }

            $record->used_at = Carbon::now();
            $record->user_id = $actor->id;
            $record->save();

            $binding = McBinding::firstOrNew(['player_uuid' => $record->player_uuid]);
            $binding->user_id = $actor->id;
            $binding->player_name = $record->player_name;
            $binding->server_key = $record->server_key;
            $binding->save();

            // Queue an instant feedback message for the player.
            $feedback = new McOutboxMessage();
            $feedback->server_key = $record->server_key;
            $feedback->type = McOutboxMessage::TYPE_BIND_SUCCESS;
            $feedback->title = $this->messages->get('outbox.bind_success_title');
            $feedback->body = $this->messages->get('outbox.bind_success_body', [
                'username' => (string) $actor->username,
            ]);
            $feedback->target_uuid = $record->player_uuid;
            $feedback->save();

            return ['binding' => $binding];
        });

        if (isset($result['error'])) {
            return $this->fail($result['error'], $result['status'], $result['replace'] ?? []);
        }

        return $this->json([
            'ok' => true,
            'binding' => $result['binding']->toApiPayload(),
        ], 201);
    }

    private function unlink($actor): ResponseInterface
    {
        $binding = McBinding::where('user_id', $actor->id)->first();

        if (! $binding) {
            return $this->fail('link_not_bound', 404);
        }

        $playerUuid = $binding->player_uuid;
        $binding->delete();

        // Queue an instant feedback message for the player.
        $feedback = new McOutboxMessage();
        $feedback->server_key = null; // deliver to all servers
        $feedback->type = McOutboxMessage::TYPE_BIND_UNLINKED;
        $feedback->title = $this->messages->get('outbox.bind_unlinked_title');
        $feedback->body = $this->messages->get('outbox.bind_unlinked_body');
        $feedback->target_uuid = $playerUuid;
        $feedback->save();

        return $this->json(['ok' => true]);
    }
}
