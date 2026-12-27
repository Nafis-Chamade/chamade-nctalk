<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Traits;

use OCA\ChamadeTalk\AppInfo\Application;

/**
 * The one gateway this addon talks to, and the two addresses it uses there.
 *
 * Nothing in a request ever chooses them: the callback receives this
 * instance's `api_secret`, the backend receives the messages.
 *
 * Requires $this->config (IConfig) and $this->appManager (IAppManager).
 */
trait Gateway {

    /** What the administrator set with occ (`gateway_url`), else the website of info.xml. */
    protected function gatewayUrl(): string {
        $url = $this->config->getAppValue(Application::APP_ID, 'gateway_url', '');
        if ($url === '') {
            $info = $this->appManager->getAppInfo(Application::APP_ID);
            $url = (is_array($info) ? (string) ($info['website'] ?? '') : '') ?: 'https://chamade.io';
        }
        return rtrim($url, '/');
    }

    protected function callbackUrl(): string {
        return $this->gatewayUrl() . '/api/nctalk/callback';
    }

    protected function backendUrl(): string {
        // Concatenated so that the branding script leaves it alone.
        return $this->gatewayUrl() . '/api/maquis' . 'ard';
    }

    /** Whether a link names another callback than ours: it was made by somebody else, or for another gateway. */
    protected function isForeignLink(): bool {
        return !in_array($this->request->getParam('callback_url', ''), ['', $this->callbackUrl()], true);
    }
}
