<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Controller;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Service\E2eeService;
use OCA\ChamadeTalk\Service\TalkApiService;
use OCA\ChamadeTalk\Traits\HmacVerification;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Unified chat send endpoint introduced in addon v3.0.
 *
 * The legacy path is Chamade posting via OCS `POST /chat/{token}` using
 * the bot user's credentials directly. That still works (and remains the
 * fallback for addon ≤ v2.5.0) but centralises chat sending on the NC
 * server: we have no place to add E2EE decrypt, throttling, or enrichment.
 *
 * v3.0+ introduces this addon-local endpoint so the send path goes
 * through our code. V1 of this controller accepts a plaintext `content`
 * and forwards via TalkApiService — identical semantics to the OCS path.
 * The `encrypted` payload (see docs/E2EE.md) is accepted by the contract
 * but returns 501 until task #6 ships the decrypt logic.
 *
 * Capability detection: Chamade reads `capabilities: ["unified_send"]`
 * from the connect callback + heartbeat, and only routes here when the
 * capability is announced. Missing/absent → OCS fallback.
 */
class MessageController extends Controller {

    use HmacVerification;

    public function __construct(
        string $appName,
        IRequest $request,
        private IConfig $config,
        private IUserManager $userManager,
        private TalkApiService $talkApi,
        private E2eeService $e2ee,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * POST /api/v1/messages/{token}
     *
     * Body:
     *   {
     *     "bot_username": "bot_xxx",          // required, which bot user posts
     *     "content": "plaintext"              // OR
     *     "encrypted": { ... }                // see docs/E2EE.md §2
     *   }
     *
     * Exactly one of `content` / `encrypted` must be present.
     *
     * @PublicPage
     * @NoCSRFRequired
     */
    public function send(string $token): JSONResponse {
        if (!$this->verifyHmac()) {
            return new JSONResponse(['error' => 'Invalid HMAC'], 403);
        }

        $botUsername = $this->request->getParam('bot_username', '');
        $content = $this->request->getParam('content', null);
        $encrypted = $this->request->getParam('encrypted', null);

        if (empty($token) || empty($botUsername)) {
            return new JSONResponse(['error' => 'token and bot_username required'], 400);
        }

        if ($content !== null && $encrypted !== null) {
            return new JSONResponse(
                ['error' => 'content and encrypted are mutually exclusive'],
                400,
            );
        }

        if ($content === null && $encrypted === null) {
            return new JSONResponse(
                ['error' => 'one of content or encrypted is required'],
                400,
            );
        }

        if ($encrypted !== null) {
            if (!is_array($encrypted) || !isset($encrypted['scheme'], $encrypted['recipients'])) {
                return new JSONResponse(['error' => 'invalid encrypted block'], 400);
            }
            if (!$this->e2ee->isEnabled()) {
                // Shim is ahead of the admin — the addon hasn't toggled
                // E2EE on, so we can't decrypt. Fail loud rather than
                // leak plaintext or a lossy fallback.
                return new JSONResponse(
                    ['error' => 'E2EE not enabled on this addon'],
                    409,
                );
            }
            try {
                $plaintext = $this->e2ee->decrypt($encrypted);
            } catch (\Throwable $e) {
                $this->logger->warning(
                    'E2EE decrypt failed: ' . $e->getMessage(),
                    ['app' => Application::APP_ID],
                );
                return new JSONResponse(['error' => 'decrypt failed'], 400);
            }
            $content = $plaintext;
            // Fall through to the plaintext send path below.
        }

        if (!is_string($content) || $content === '') {
            return new JSONResponse(['error' => 'content must be a non-empty string'], 400);
        }

        $user = $this->userManager->get($botUsername);
        if ($user === null) {
            return new JSONResponse(['error' => 'Bot user not found'], 404);
        }

        $password = $this->getBotPassword($botUsername);
        if (empty($password)) {
            return new JSONResponse(['error' => 'Bot user has no stored credentials'], 500);
        }

        $ok = $this->talkApi->sendMessage($token, $content, $botUsername, $password);
        if (!$ok) {
            return new JSONResponse(['error' => 'Failed to post message'], 500);
        }

        return new JSONResponse(['status' => 'ok']);
    }

    private function getBotPassword(string $username): string {
        $passwords = json_decode(
            $this->config->getAppValue(Application::APP_ID, 'bot_passwords', '{}'),
            true,
        ) ?: [];
        return $passwords[$username] ?? '';
    }
}
