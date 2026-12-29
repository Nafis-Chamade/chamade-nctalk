<?php
declare(strict_types=1);

namespace OCA\ChamadeTalk\Service;

use OCA\ChamadeTalk\AppInfo\Application;
use OCP\IConfig;
use OCP\IURLGenerator;

class AddonConfig {
    public function __construct(private IConfig $config, private IURLGenerator $urls) {}

    public static function validateOrigin(string $origin): string {
        $origin = rtrim($origin, '/');
        $url = parse_url($origin);
        if (!$url || ($url['scheme'] ?? '') !== 'https'
            || !filter_var($url['host'] ?? '', FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || array_diff(array_keys($url), ['scheme', 'host', 'port'])) {
            throw new \InvalidArgumentException('invalid Chamade origin');
        }
        return $origin;
    }

    public function origin(): string {
        return self::validateOrigin($this->config->getAppValue(Application::APP_ID, 'instance_origin', 'https://chamade.io'));
    }

    public function ncUrl(): string {
        return rtrim($this->urls->getAbsoluteURL('/'), '/');
    }

    public function webhook(): string {
        return 'https://hooks.' . parse_url($this->origin(), PHP_URL_HOST) . '/api/nctalk/chat';
    }

    public function startUrl(): string {
        return $this->origin() . '/connect/start?' . http_build_query([
            'platform' => 'nctalk', 'mode' => 'addon', 'nc_url' => $this->ncUrl(),
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
