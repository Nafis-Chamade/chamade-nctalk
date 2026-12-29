<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\AppInfo;

use OCA\ChamadeTalk\Listener\AttendeesListener;
use OCA\ChamadeTalk\Listener\ChatListener;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {

    public const APP_ID = 'chamade_talk'; // Replaced with {brand_id}_talk on deploy

    public function __construct(array $params = []) {
        parent::__construct(self::APP_ID, $params);
    }

    public function register(IRegistrationContext $context): void {
        // Talk events — registered unconditionally. We pass FQCN strings, not
        // class references, so no autoload happens at registration time. If
        // Talk (spreed) is not installed at runtime, the events simply never
        // fire and our listeners are never instantiated. A class_exists guard
        // here would be a bug: at bootstrap time the spreed app's autoloader
        // is not yet registered, so class_exists returns false even when
        // Talk is installed, silently breaking all listener registrations.
        $context->registerEventListener('OCA\Talk\Events\BotInvokeEvent', ChatListener::class);
        $context->registerEventListener('OCA\Talk\Events\AttendeesAddedEvent', AttendeesListener::class);
    }

    public function boot(IBootContext $context): void {
    }
}
