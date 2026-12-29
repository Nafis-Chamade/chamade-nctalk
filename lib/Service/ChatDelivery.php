<?php
declare(strict_types=1);

namespace OCA\ChamadeTalk\Service;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\BackgroundJob\RetryChat;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

class ChatDelivery {
    private const DELAYS = [60, 180, 600, 1200, 1200];

    public function __construct(
        private AddonConfig $addon, private AddonBots $bots, private IAppConfig $config,
        private IJobList $jobs, private ITimeFactory $time,
        private IClientService $clients, private LoggerInterface $logger,
    ) {}

    public function retry(string $ref): void {
        $data = json_decode($this->config->getValueString(Application::APP_ID, $ref, lazy: true), true);
        if (is_array($data)) {
            $this->send($data['uid'], $data['body'], $ref, $data['started'], $data['attempt']);
        }
    }

    public function send(string $uid, string $body, ?string $ref = null, int $started = 0, int $attempt = 0): void {
        $now = $this->time->getTime();
        $started = $started ?: $now;
        $secret = $this->bots->secret($uid);
        $status = 204;
        if ($secret !== '' && $now < $started + 3600) {
            $timestamp = (string) $now;
            $nonce = bin2hex(random_bytes(16));
            $signature = 'v1=' . hash_hmac('sha256', "v1\n{$timestamp}\n{$nonce}\n{$body}", $secret);
            try {
                $status = $this->clients->newClient()->post($this->addon->webhook(), [
                    'headers' => ['Content-Type' => 'application/json',
                        'X-Maquisard-Timestamp' => $timestamp, 'X-Maquisard-Random' => $nonce,
                        'X-Maquisard-Signature' => $signature],
                    'body' => $body, 'timeout' => 5, 'connect_timeout' => 3,
                    'allow_redirects' => false, 'http_errors' => false,
                ])->getStatusCode();
            } catch (\Exception) {
                $status = 0;
            }
        } elseif ($secret !== '') {
            $status = 0;
        }
        $now = $this->time->getTime();
        if (($status === 0 || in_array($status, [429, 502, 503, 504], true))
            && isset(self::DELAYS[$attempt]) && $now < $started + 3600) {
            $ref ??= $this->bots->retryPrefix($uid) . bin2hex(random_bytes(6));
            try {
                $this->config->setValueString(Application::APP_ID, $ref,
                    json_encode(['uid' => $uid, 'body' => $body, 'started' => $started, 'attempt' => $attempt + 1], JSON_THROW_ON_ERROR),
                    lazy: true, sensitive: true);
                $this->jobs->scheduleAfter(RetryChat::class, min($started + 3600, $now + self::DELAYS[$attempt]), $ref);
                return;
            } catch (\Exception) {
                $status = 0;
            }
        }
        if ($ref !== null) {
            $this->config->deleteKey(Application::APP_ID, $ref);
            $this->jobs->remove(RetryChat::class, $ref);
        }
        if ($status < 200 || $status >= 300) {
            $this->logger->warning('Talk chat webhook delivery failed', ['app' => Application::APP_ID]);
        }
    }
}
