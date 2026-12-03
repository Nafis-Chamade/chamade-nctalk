<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Service;

use OCA\ChamadeTalk\AppInfo\Application;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Addon-side E2EE service for the sealed-box-x25519 scheme.
 *
 * The addon holds its own curve25519 keypair (stored in appconfig — it
 * lives on the user's own Nextcloud server, so this is still inside the
 * user's trust boundary; Chamade never sees it). Peer devices are
 * identified by `device_id = addon-|shim-{hex(sha256(pubkey))[:16]}`; the
 * admin lists them in the settings page.
 *
 * The wire contract is frozen in chamade/docs/E2EE.md — any change here
 * must first land there.
 */
class E2eeService {

    public const SCHEME = 'sealed-box-x25519';
    private const ROLE_ADDON = 'addon';
    private const ROLE_SHIM = 'shim';

    // appconfig keys
    private const KEY_ENABLED = 'e2ee_enabled';
    private const KEY_PUBKEY = 'e2ee_pubkey_b64';
    private const KEY_PRIVKEY = 'e2ee_privkey_b64';
    private const KEY_DEVICES = 'e2ee_devices';
    private const KEY_LAST_ENCRYPT = 'e2ee_last_encrypt_ok_at';
    private const KEY_LAST_DECRYPT = 'e2ee_last_decrypt_ok_at';

    public function __construct(
        private IConfig $config,
        private IClientService $clientService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * POST the current addon state to Chamade /api/e2ee/heartbeat so the
     * dashboard's 4 LEDs reflect reality. Fire-and-forget — failures are
     * logged but never bubble up to the admin UI (the admin already saw
     * the local state change succeed).
     *
     * Auth: `api_secret` (the same one Chamade stored at connect time) is
     * placed in the body. Fan-out: the addon doesn't know per-Chamade-user
     * connection_ids, so heartbeat is identified by api_secret alone and
     * Chamade updates every matching active connection.
     */
    public function pushHeartbeat(): void {
        $apiSecret = $this->config->getAppValue(Application::APP_ID, 'api_secret', '');
        $callbackUrl = $this->config->getAppValue(Application::APP_ID, 'callback_url', '');
        if ($apiSecret === '' || $callbackUrl === '') {
            return; // not paired yet — nothing to do
        }

        // Derive the Chamade base URL from callback_url. Stable since the
        // connect flow always uses `${base}/api/nctalk/callback`.
        $base = preg_replace('#/api/nctalk/callback/?$#', '', rtrim($callbackUrl, '/'));
        if ($base === $callbackUrl) {
            // Unexpected callback shape — bail rather than guess.
            $this->logger->warning(
                "[e2ee] heartbeat skipped: callback_url shape unexpected ({$callbackUrl})",
                ['app' => Application::APP_ID]
            );
            return;
        }

        $url = $base . '/api/e2ee/heartbeat';
        $payload = [
            'platform' => 'nctalk',
            'api_secret' => $apiSecret,
            'capabilities' => ['unified_send'],
            'e2ee_schemes' => $this->isEnabled() ? [self::SCHEME] : [],
            'stats' => [
                'devices_paired' => count($this->listDevices()),
                'last_encrypt_ok_at' => (int)$this->config->getAppValue(
                    Application::APP_ID, self::KEY_LAST_ENCRYPT, '0'
                ),
                'last_decrypt_ok_at' => (int)$this->config->getAppValue(
                    Application::APP_ID, self::KEY_LAST_DECRYPT, '0'
                ),
            ],
        ];
        $body = json_encode($payload);
        if ($body === false) {
            return;
        }

        try {
            $client = $this->clientService->newClient();
            $client->post($url, [
                'headers' => ['Content-Type' => 'application/json'],
                'body' => $body,
                'timeout' => 5,
            ]);
        } catch (\Exception $e) {
            $this->logger->warning(
                "[e2ee] heartbeat POST failed: " . $e->getMessage(),
                ['app' => Application::APP_ID]
            );
        }
    }

    // ── State ────────────────────────────────────────────────────────────

    public function isEnabled(): bool {
        return $this->config->getAppValue(Application::APP_ID, self::KEY_ENABLED, '') === '1';
    }

    public function isAvailable(): bool {
        // ext-sodium ships with PHP 7.2+ but defensive check — some stripped
        // distros (alpine, certain shared hostings) disable it.
        return function_exists('sodium_crypto_box_keypair')
            && function_exists('sodium_crypto_box_seal')
            && function_exists('sodium_crypto_box_seal_open');
    }

    public function enable(): void {
        if (!$this->hasKeypair()) {
            $this->generateKeypair();
        }
        $this->config->setAppValue(Application::APP_ID, self::KEY_ENABLED, '1');
        $this->logger->info('[e2ee] enabled', ['app' => Application::APP_ID]);
    }

    public function disable(): void {
        $this->config->setAppValue(Application::APP_ID, self::KEY_ENABLED, '');
        $this->logger->info('[e2ee] disabled', ['app' => Application::APP_ID]);
    }

    public function regenerateKeypair(): void {
        $this->generateKeypair();
        // Devices keep their entries — they're still valid recipients of
        // messages encrypted by the addon. But the shims will need the new
        // addon pubkey pasted back into their keystore to decrypt replies
        // (or to encrypt to us) — document in admin UI.
        $this->logger->info('[e2ee] keypair regenerated', ['app' => Application::APP_ID]);
    }

    // ── Keypair access ───────────────────────────────────────────────────

    public function getAddonPubkeyB64(): string {
        return $this->config->getAppValue(Application::APP_ID, self::KEY_PUBKEY, '');
    }

    public function getAddonDeviceId(): string {
        $pub = $this->getAddonPubkeyB64();
        if ($pub === '') {
            return '';
        }
        return self::deriveDeviceId(self::ROLE_ADDON, base64_decode($pub, true) ?: '');
    }

    public function getAddonFingerprint(): string {
        $pub = $this->getAddonPubkeyB64();
        if ($pub === '') {
            return '';
        }
        return self::deriveFingerprint(base64_decode($pub, true) ?: '');
    }

    // ── Devices ──────────────────────────────────────────────────────────

    /**
     * @return list<array{device_id:string, pubkey_b64:string, fingerprint:string, label:string, added_at:int}>
     */
    public function listDevices(): array {
        $raw = $this->config->getAppValue(Application::APP_ID, self::KEY_DEVICES, '[]');
        $list = json_decode($raw, true);
        return is_array($list) ? array_values($list) : [];
    }

    public function addDevice(string $pubkeyB64, string $label): ?array {
        $raw = base64_decode($pubkeyB64, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            return null;
        }
        $deviceId = self::deriveDeviceId(self::ROLE_SHIM, $raw);
        $fingerprint = self::deriveFingerprint($raw);

        $devices = $this->listDevices();
        // Idempotent: same pubkey already registered → update label only.
        foreach ($devices as $i => $dev) {
            if ($dev['device_id'] === $deviceId) {
                $devices[$i]['label'] = $label !== '' ? $label : $dev['label'];
                $this->persistDevices($devices);
                return $devices[$i];
            }
        }

        $entry = [
            'device_id' => $deviceId,
            'pubkey_b64' => $pubkeyB64,
            'fingerprint' => $fingerprint,
            'label' => $label,
            'added_at' => time(),
        ];
        $devices[] = $entry;
        $this->persistDevices($devices);
        $this->logger->info('[e2ee] added device ' . $deviceId, ['app' => Application::APP_ID]);
        return $entry;
    }

    public function removeDevice(string $deviceId): bool {
        $devices = $this->listDevices();
        $filtered = array_values(array_filter(
            $devices,
            fn($d) => ($d['device_id'] ?? '') !== $deviceId,
        ));
        if (count($filtered) === count($devices)) {
            return false;
        }
        $this->persistDevices($filtered);
        $this->logger->info('[e2ee] removed device ' . $deviceId, ['app' => Application::APP_ID]);
        return true;
    }

    // ── Encrypt / decrypt ────────────────────────────────────────────────

    /**
     * Encrypt plaintext for every registered device.
     * Returns null if no devices are registered (nothing to encrypt to).
     *
     * @return array{scheme:string, recipients:list<array{device_id:string, ciphertext_b64:string}>, metadata:array}|null
     */
    public function encrypt(string $plaintext): ?array {
        $devices = $this->listDevices();
        if (empty($devices)) {
            return null;
        }
        $recipients = [];
        foreach ($devices as $dev) {
            $raw = base64_decode($dev['pubkey_b64'], true);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
                $this->logger->warning(
                    "[e2ee] skipping device {$dev['device_id']}: invalid pubkey",
                    ['app' => Application::APP_ID],
                );
                continue;
            }
            $ct = sodium_crypto_box_seal($plaintext, $raw);
            $recipients[] = [
                'device_id' => $dev['device_id'],
                'ciphertext_b64' => base64_encode($ct),
            ];
        }
        if (empty($recipients)) {
            return null;
        }
        $this->markLastEncrypt();
        return [
            'scheme' => self::SCHEME,
            'recipients' => $recipients,
            'metadata' => new \stdClass(),  // JSON {} — never inspected by Chamade.
        ];
    }

    /**
     * Decrypt the recipient entry matching our own device_id.
     * Throws on invalid block / no matching recipient / crypto failure.
     */
    public function decrypt(array $block): string {
        if (($block['scheme'] ?? '') !== self::SCHEME) {
            throw new \RuntimeException("unsupported scheme: " . ($block['scheme'] ?? '(none)'));
        }
        $recipients = $block['recipients'] ?? [];
        if (!is_array($recipients) || empty($recipients)) {
            throw new \RuntimeException('recipients missing');
        }
        $ownDeviceId = $this->getAddonDeviceId();
        if ($ownDeviceId === '') {
            throw new \RuntimeException('addon keypair not initialised');
        }
        $match = null;
        foreach ($recipients as $r) {
            if (is_array($r) && ($r['device_id'] ?? '') === $ownDeviceId) {
                $match = $r;
                break;
            }
        }
        if ($match === null) {
            throw new \RuntimeException("no recipient for device_id={$ownDeviceId}");
        }
        $ct = base64_decode((string)$match['ciphertext_b64'], true);
        if ($ct === false) {
            throw new \RuntimeException('invalid ciphertext_b64');
        }
        $pub = base64_decode($this->getAddonPubkeyB64(), true) ?: '';
        $priv = base64_decode(
            $this->config->getAppValue(Application::APP_ID, self::KEY_PRIVKEY, ''),
            true,
        );
        if (!is_string($priv) || strlen($priv) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
            throw new \RuntimeException('addon privkey missing/invalid');
        }
        // sodium expects a combined keypair (priv || pub) for seal_open.
        $keypair = sodium_crypto_box_keypair_from_secretkey_and_publickey($priv, $pub);
        $plain = sodium_crypto_box_seal_open($ct, $keypair);
        if ($plain === false) {
            throw new \RuntimeException('decryption failed');
        }
        $this->markLastDecrypt();
        return $plain;
    }

    // ── Status payload (for heartbeat to Chamade) ────────────────────────

    /**
     * @return array{e2ee_enabled:bool, devices_registered:int, last_encrypt_ok_at:int, last_decrypt_ok_at:int}
     */
    public function statusPayload(): array {
        return [
            'e2ee_enabled' => $this->isEnabled(),
            'devices_registered' => count($this->listDevices()),
            'last_encrypt_ok_at' => (int)$this->config->getAppValue(
                Application::APP_ID, self::KEY_LAST_ENCRYPT, '0',
            ),
            'last_decrypt_ok_at' => (int)$this->config->getAppValue(
                Application::APP_ID, self::KEY_LAST_DECRYPT, '0',
            ),
        ];
    }

    // ── Internals ────────────────────────────────────────────────────────

    private function hasKeypair(): bool {
        return $this->getAddonPubkeyB64() !== ''
            && $this->config->getAppValue(Application::APP_ID, self::KEY_PRIVKEY, '') !== '';
    }

    private function generateKeypair(): void {
        $keypair = sodium_crypto_box_keypair();
        $pub = sodium_crypto_box_publickey($keypair);
        $priv = sodium_crypto_box_secretkey($keypair);
        $this->config->setAppValue(Application::APP_ID, self::KEY_PUBKEY, base64_encode($pub));
        $this->config->setAppValue(Application::APP_ID, self::KEY_PRIVKEY, base64_encode($priv));
    }

    private function persistDevices(array $devices): void {
        $this->config->setAppValue(
            Application::APP_ID, self::KEY_DEVICES, json_encode(array_values($devices)),
        );
    }

    private function markLastEncrypt(): void {
        $this->config->setAppValue(Application::APP_ID, self::KEY_LAST_ENCRYPT, (string)time());
    }

    private function markLastDecrypt(): void {
        $this->config->setAppValue(Application::APP_ID, self::KEY_LAST_DECRYPT, (string)time());
    }

    // ── Static helpers (device_id + fingerprint derivation) ──────────────

    /** role ∈ {"addon", "shim"}, raw = 32-byte curve25519 pubkey */
    public static function deriveDeviceId(string $role, string $pubkeyRaw): string {
        $hash = bin2hex(hash('sha256', $pubkeyRaw, true));
        return $role . '-' . substr($hash, 0, 16);
    }

    /** Grouped hex fingerprint for human paste-compare (see docs/E2EE.md §4.2). */
    public static function deriveFingerprint(string $pubkeyRaw): string {
        $hex = bin2hex(hash('sha256', $pubkeyRaw, true));
        return trim(chunk_split($hex, 4, ' '));
    }
}
