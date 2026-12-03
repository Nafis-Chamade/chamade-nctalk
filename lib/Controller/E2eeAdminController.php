<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Controller;

use OCA\ChamadeTalk\Service\E2eeService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Admin-only UI controller for the E2EE section.
 *
 * All actions are scoped to NC admin session + CSRF — this is the
 * user-facing keypair management surface, not an external API. HMAC
 * (addon webhooks from Chamade/Chamade) is handled elsewhere.
 *
 * No-op-safe: enabling E2EE without devices registered is allowed; the
 * encrypt path bails out when there are no recipients (see ChatListener).
 */
class E2eeAdminController extends Controller {

    public function __construct(
        string $appName,
        IRequest $request,
        private E2eeService $e2ee,
    ) {
        parent::__construct($appName, $request);
    }

    /** POST /settings/e2ee/toggle — body {enabled: bool} */
    public function toggle(): JSONResponse {
        if (!$this->e2ee->isAvailable()) {
            return new JSONResponse(['error' => 'libsodium is not available on this PHP install'], 500);
        }
        $enabled = (bool)$this->request->getParam('enabled', false);
        if ($enabled) {
            $this->e2ee->enable();
        } else {
            $this->e2ee->disable();
        }
        $this->e2ee->pushHeartbeat();
        return new JSONResponse([
            'enabled' => $this->e2ee->isEnabled(),
            'addon_pubkey_b64' => $this->e2ee->getAddonPubkeyB64(),
            'addon_device_id' => $this->e2ee->getAddonDeviceId(),
            'addon_fingerprint' => $this->e2ee->getAddonFingerprint(),
        ]);
    }

    /** POST /settings/e2ee/regenerate */
    public function regenerate(): JSONResponse {
        if (!$this->e2ee->isAvailable()) {
            return new JSONResponse(['error' => 'libsodium is not available on this PHP install'], 500);
        }
        $this->e2ee->regenerateKeypair();
        $this->e2ee->pushHeartbeat();
        return new JSONResponse([
            'addon_pubkey_b64' => $this->e2ee->getAddonPubkeyB64(),
            'addon_device_id' => $this->e2ee->getAddonDeviceId(),
            'addon_fingerprint' => $this->e2ee->getAddonFingerprint(),
        ]);
    }

    /** POST /settings/e2ee/devices — body {pubkey_b64, label?} */
    public function addDevice(): JSONResponse {
        $pubkey = trim((string)$this->request->getParam('pubkey_b64', ''));
        $label = trim((string)$this->request->getParam('label', ''));
        if ($pubkey === '') {
            return new JSONResponse(['error' => 'pubkey_b64 required'], 400);
        }
        $entry = $this->e2ee->addDevice($pubkey, $label);
        if ($entry === null) {
            return new JSONResponse(['error' => 'invalid pubkey (must be 32-byte curve25519 base64)'], 400);
        }
        $this->e2ee->pushHeartbeat();
        return new JSONResponse(['device' => $entry, 'devices' => $this->e2ee->listDevices()]);
    }

    /** DELETE /settings/e2ee/devices/{deviceId} */
    public function removeDevice(string $deviceId): JSONResponse {
        $ok = $this->e2ee->removeDevice($deviceId);
        if (!$ok) {
            return new JSONResponse(['error' => 'device not found'], 404);
        }
        $this->e2ee->pushHeartbeat();
        return new JSONResponse(['devices' => $this->e2ee->listDevices()]);
    }
}
