<?php
declare(strict_types=1);

namespace OCA\ChamadeTalk\Service;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\BackgroundJob\RetryChat;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;

class AddonBots {
    public function __construct(
        private IAppConfig $secrets, private IConfig $config,
        private IDBConnection $db, private IUserManager $users,
        private IGroupManager $groups,
        private IJobList $jobs,
    ) {}

    // The appconfig primary key makes claims atomic across PHP workers/restarts.
    public function claim(string $kind, string $value): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('appconfig')->values([
            'appid' => $qb->createNamedParameter(Application::APP_ID),
            'configkey' => $qb->createNamedParameter($this->key($kind, $value)),
            'configvalue' => $qb->createNamedParameter('1'),
            'lazy' => $qb->createNamedParameter(1),
        ]);
        try {
            return $qb->executeStatement() === 1;
        } catch (Exception $e) {
            if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            return false;
        }
    }

    public function secret(string $uid, bool $retired = false): string {
        return $this->secrets->getValueString(Application::APP_ID, $this->key($retired ? 'retired_secret' : 'bot_secret', $uid));
    }

    private function key(string $kind, string $value): string {
        // SHA-256 base64url: 43 bytes; longest prefix is 15, below NC's 64.
        return $kind . '_' . rtrim(strtr(base64_encode(hash('sha256', $value, true)), '+/', '-_'), '=');
    }

    public function isBot(string $uid): bool {
        return $this->secret($uid) !== '';
    }

    public function retryPrefix(string $uid): string {
        return $this->key('retry', $uid) . '_';
    }

    public function clearRetries(?string $uid = null): void {
        $prefix = $uid === null ? 'retry_' : $this->retryPrefix($uid);
        foreach ($this->secrets->getKeys(Application::APP_ID) as $key) {
            if (!str_starts_with($key, $prefix)) { continue; }
            $this->secrets->deleteKey(Application::APP_ID, $key);
            $this->jobs->remove(RetryChat::class, $key);
        }
        if ($uid === null) { $this->jobs->remove(RetryChat::class); }
    }

    private function groupId(): string {
        return str_replace('_talk', '', Application::APP_ID) . '-bots';
    }

    public function register(string $uid, string $secret): void {
        $gid = $this->groupId();
        // A concurrent creator can win between get and createGroup.
        $group = $this->groups->get($gid) ?? $this->groups->createGroup($gid) ?? $this->groups->get($gid);
        if ($group === null) {
            throw new \RuntimeException('Bot group creation failed');
        }
        $group->addUser($this->users->get($uid));
        $this->secrets->setValueString(Application::APP_ID, $this->key('bot_secret', $uid), $secret, sensitive: true);
    }

    public function remove(string $uid, bool $tombstone = true): bool {
        $secret = $this->secret($uid);
        if ($secret === '') {
            if ($this->secret($uid, true) === '' || $this->users->get($uid) !== null) {
                return false;
            }
        } else {
            $user = $this->users->get($uid);
            if ($user !== null && !$user->delete()) {
                return false;
            }
            if ($this->users->get($uid) !== null) {
                return false;
            }
            // Private authentication tombstone: only DELETE may use it, never GET.
            if ($tombstone) {
                $this->secrets->setValueString(Application::APP_ID, $this->key('retired_secret', $uid), $secret, sensitive: true);
            }
            $this->secrets->deleteKey(Application::APP_ID, $this->key('bot_secret', $uid));
        }
        $this->config->deleteAppValue(Application::APP_ID, $this->key('bot_rooms', $uid));
        $this->clearRetries($uid);
        return true;
    }
}
