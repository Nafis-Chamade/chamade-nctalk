<?php
declare(strict_types=1);

namespace OCA\ChamadeTalk\BackgroundJob;

use OCA\ChamadeTalk\Service\ChatDelivery;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

class RetryChat extends QueuedJob {
    public function __construct(ITimeFactory $time, private ChatDelivery $delivery) {
        parent::__construct($time);
    }

    protected function run($argument): void {
        $this->delivery->retry($argument);
    }
}
