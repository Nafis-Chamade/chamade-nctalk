<?php
declare(strict_types=1);

namespace OCA\ChamadeTalk\Controller;

use OCA\ChamadeTalk\Service\AddonBots;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\{IRequest, IUserManager};

class BotUserController extends Controller {
    public function __construct(
        string $appName, IRequest $request, private AddonBots $bots, private IUserManager $users,
    ) {
        parent::__construct($appName, $request);
    }

    private function verify(string $uid, string $method): bool {
        $timestamp = $this->request->getHeader('X-Maquisard-Timestamp');
        $nonce = $this->request->getHeader('X-Maquisard-Random');
        $signature = $this->request->getHeader('X-Maquisard-Signature');
        $uri = $this->request->getRequestUri();
        $path = explode('?', $uri, 2)[0];
        $body = file_get_contents('php://input');
        $secret = $this->bots->secret($uid);
        if ($secret === '' && $method === 'DELETE') {
            $secret = $this->bots->secret($uid, true);
        }
        if ($secret === '' || !preg_match('/^[0-9]{1,12}$/D', $timestamp)
            || abs(time() - (int) $timestamp) > 300 || !preg_match('/^[a-f0-9]{32}$/D', $nonce)
            || $this->request->getMethod() !== $method || $path !== $uri || $body !== '') {
            return false;
        }
        $expected = 'v1=' . hash_hmac('sha256', "v1\n$method\n$path\n\n$timestamp\n$nonce", $secret);
        return hash_equals($expected, $signature) && $this->bots->claim('nonce', $uid . ':' . $nonce);
    }

    /**
     * @PublicPage
     * @NoCSRFRequired
     */
    public function show(string $uid): JSONResponse {
        if (!$this->verify($uid, 'GET') || $this->users->get($uid) === null) {
            return new JSONResponse(['error' => 'Preuve refusée'], 403);
        }
        return new JSONResponse(['bot_uid' => $uid]);
    }

    /**
     * @PublicPage
     * @NoCSRFRequired
     */
    public function delete(string $uid): JSONResponse {
        if (!$this->verify($uid, 'DELETE')) {
            return new JSONResponse(['error' => 'Retrait refusé'], 403);
        }
        return $this->bots->remove($uid)
            ? new JSONResponse(null, 204)
            : new JSONResponse(['error' => 'Retrait à reprendre'], 503);
    }
}
