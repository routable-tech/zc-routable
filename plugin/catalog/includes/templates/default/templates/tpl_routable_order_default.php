<?php

/**
 * The order's page: confirming, paying again, thank you. The content is built and escaped by
 * {@see \Routable\ZenCart\Checkout\OrderPageView}; a template override can restyle it around $routableContent.
 *
 * @var string $routableHeading
 * @var string $routableContent
 */

?>
<div class="centerColumn" id="routableOrder">
    <h1 id="routableOrderHeading"><?= htmlspecialchars($routableHeading, ENT_QUOTES, 'UTF-8') ?></h1>
    <?php if ($messageStack->size('routable_order') > 0) {
        echo $messageStack->output('routable_order');
    } ?>
    <?= $routableContent ?>
</div>
