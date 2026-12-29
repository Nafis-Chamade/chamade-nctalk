<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
$urls = \OCP\Server::get(\OCP\IURLGenerator::class);
?>
<div class="guest-box">
    <h2><?php p($l->t('Allow Chamade')); ?></h2>
    <p><?php p($l->t('Nextcloud creates a user for the bot and gives its password to %s. The bot reads and writes only in its own conversations.', [$_['instance_origin']])); ?></p>
    <p><?php p($l->t('Go on only if you have just asked for this in Chamade: the bot answers for the Chamade account that made this link.')); ?></p>
    <form method="POST" action="<?php p($urls->linkToRoute(\OCA\ChamadeTalk\AppInfo\Application::APP_ID . '.authorize.approve')); ?>">
        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
        <input type="hidden" name="state" value="<?php p($_['state']); ?>">
        <button type="submit" class="primary"><?php p($l->t('Create the bot')); ?></button>
    </form>
</div>
