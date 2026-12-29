<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
$urls = \OCP\Server::get(\OCP\IURLGenerator::class);
?>
<div class="section">
    <h2>Chamade</h2>
    <p><?php p($l->t('Your own AI agent answers in Nextcloud Talk, as a user of this Nextcloud made for it.')); ?></p>
    <p><a class="button primary" href="<?php p($_['start_url']); ?>"><?php p($l->t('Connect to Chamade')); ?></a></p>
    <p><?php p($l->t('You sign in to Chamade, then come back here to allow the bot.')); ?></p>
    <form method="POST" action="<?php p($urls->linkToRoute(\OCA\ChamadeTalk\AppInfo\Application::APP_ID . '.settings.save')); ?>">
        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
        <label for="instance-origin"><?php p($l->t('Chamade address')); ?></label>
        <input id="instance-origin" type="url" name="instance_origin" required style="width: 320px" value="<?php p($_['instance_origin']); ?>">
        <button type="submit"><?php p($l->t('Save')); ?></button>
    </form>
</div>
