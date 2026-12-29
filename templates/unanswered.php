<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
?>
<div class="guest-box">
    <h2><?php p($l->t('Chamade did not answer')); ?></h2>
    <p><?php p($l->t('This Nextcloud must be able to open %s. If the bot does not appear in your Chamade setup within a minute, start again from there.', [$_['instance_origin']])); ?></p>
    <p><a class="button" href="<?php p($_['instance_origin']); ?>"><?php p($l->t('Open Chamade')); ?></a></p>
</div>
