<?php

/**
 * Modules → Routable connection: the account's connection, the webhook, the routing profile and checkout brand.
 * The logic is {@see \Routable\ZenCart\Admin\ConnectionPage}; this file is Zen Cart's admin page around it.
 */

declare(strict_types=1);

require 'includes/application_top.php';
require_once dirname(__DIR__) . '/catalog/includes/modules/payment/routable/bootstrap.php';

use Routable\ZenCart\Admin\ConnectionException;
use Routable\ZenCart\Admin\ConnectionPage;
use Routable\ZenCart\Services;
use Routable\ZenCart\Support\Text;

$routablePage = new ConnectionPage(Services::forStore(), time());
$routableAction = $_POST['action'] ?? '';

if ('POST' === ($_SERVER['REQUEST_METHOD'] ?? '') && is_string($routableAction) && '' !== $routableAction) {
    $routableMessages = $routablePage->handle($routableAction, $_POST);
    $routableState = $routablePage->state();
    if ([] === $routableState['form']) {
        foreach ($routableMessages as [$routableType, $routableText]) {
            $messageStack->add_session($routableText, $routableType);
        }
        zen_redirect(zen_href_link(FILENAME_ROUTABLE_CONNECTION));
    }
    foreach ($routableMessages as [$routableType, $routableText]) {
        $messageStack->add($routableText, $routableType);
    }
} else {
    $routableState = $routablePage->open();
    foreach ($routableState['messages'] as [$routableType, $routableText]) {
        $messageStack->add($routableText, $routableType);
    }
}

$routableProfiles = [];
$routableBrands = [];
if ($routableState['connected']) {
    try {
        [$routableProfiles, $routableBrands] = $routablePage->picks();
    } catch (ConnectionException $e) {
        $messageStack->add($e->getMessage(), 'warning');
    }
}

/**
 * Escapes for HTML.
 */
$e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$routableForm = static fn (string $action, string $confirm = ''): string => zen_draw_form('routable_' . $action, FILENAME_ROUTABLE_CONNECTION, '', 'post', '' === $confirm ? '' : 'onsubmit="return confirm(\'' . htmlspecialchars(addslashes($confirm), ENT_QUOTES, 'UTF-8') . '\');"')
    . zen_draw_hidden_field('action', $action);
$routableSelect = static function (string $name, array $choices, string $current) use ($e): string {
    $html = '<select class="form-control" name="' . $e($name) . '" id="' . $e($name) . '">';
    foreach ($choices as $id => $label) {
        $html .= '<option value="' . $e((string) $id) . '"' . ((string) $id === $current ? ' selected' : '') . '>' . $e((string) $label) . '</option>';
    }

    return $html . '</select>';
};
$routableEndpoint = $routableState['form']['endpoint'] ?? $routableState['endpoint'];
$routablePublic = $routableState['form']['public_key'] ?? $routableState['public_key'];

?>
<!doctype html>
<html <?= HTML_PARAMS ?>>
<head>
    <?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid">
    <h1><?= $e(Text::get('ROUTABLE_ADMIN_HEADING', 'Routable connection')) ?></h1>

    <div class="panel panel-default">
        <div class="panel-heading"><strong><?= $e(Text::get('ROUTABLE_ADMIN_ACCOUNT', 'Account')) ?></strong></div>
        <div class="panel-body">
            <?php if ($routableState['connected']) { ?>
                <p>
                    <?= $e(Text::format('ROUTABLE_ADMIN_CONNECTED_TO', 'Connected to %s', $routableState['account'])) ?>
                    (<?= 'pro' === $routableState['mode'] ? 'Pro' : 'Lite' ?>, <?= $routableState['live'] ? $e(Text::get('ROUTABLE_ADMIN_LIVE', 'live')) : $e(Text::get('ROUTABLE_ADMIN_TEST', 'test')) ?>)
                </p>
                <p><?= $e(Text::get('ROUTABLE_ADMIN_SECRET_KEY', 'Secret key')) ?>: <code><?= $e($routableState['secret_key']) ?></code></p>
            <?php } else { ?>
                <p><?= $e(Text::get('ROUTABLE_ADMIN_NOT_CONNECTED', 'Not connected. Enter your API endpoint and keys from Developers in your Routable dashboard.')) ?></p>
            <?php } ?>

            <?= $routableForm('connect') ?>
                <div class="form-group">
                    <label for="endpoint"><?= $e(Text::get('ROUTABLE_ADMIN_ENDPOINT', 'API endpoint')) ?></label>
                    <input type="text" class="form-control" name="endpoint" id="endpoint" value="<?= $e($routableEndpoint) ?>" placeholder="api.example.com" required>
                </div>
                <div class="form-group">
                    <label for="secret_key"><?= $e(Text::get('ROUTABLE_ADMIN_SECRET_KEY', 'Secret key')) ?></label>
                    <input type="password" class="form-control" name="secret_key" id="secret_key" value="" autocomplete="off"
                        placeholder="<?= $routableState['connected'] ? $e(Text::get('ROUTABLE_ADMIN_SECRET_KEEP', 'Leave empty to keep the saved key')) : 'sk_test_…' ?>">
                </div>
                <div class="form-group">
                    <label for="public_key"><?= $e(Text::get('ROUTABLE_ADMIN_PUBLIC_KEY', 'Public key (Pro, for card fields in the checkout)')) ?></label>
                    <input type="text" class="form-control" name="public_key" id="public_key" value="<?= $e($routablePublic) ?>" placeholder="pk_test_…" autocomplete="off">
                </div>
                <button type="submit" class="btn btn-primary"><?= $e(Text::get('ROUTABLE_ADMIN_CONNECT', 'Connect')) ?></button>
            </form>
        </div>
    </div>

    <?php if ($routableState['connected']) { ?>
        <div class="panel panel-default">
            <div class="panel-heading"><strong><?= $e(Text::get('ROUTABLE_ADMIN_WEBHOOK', 'Webhook')) ?></strong></div>
            <div class="panel-body">
                <?php if (null !== $routableState['webhook']) { ?>
                    <p><code><?= $e($routableState['webhook']['url']) ?></code> — <?= $e($routableState['webhook']['status']) ?> (<?= $e($routableState['webhook']['id']) ?>)</p>
                <?php } else { ?>
                    <p><?= $e(Text::get('ROUTABLE_ADMIN_NO_WEBHOOK', 'No webhook is set up: orders only update when shoppers come back to the store.')) ?></p>
                <?php } ?>
                <?= $routableForm('webhook_recreate') ?>
                    <button type="submit" class="btn btn-default"><?= $e(Text::get('ROUTABLE_ADMIN_WEBHOOK_RECREATE', 'Set up again')) ?></button>
                </form>
                <?php if (null !== $routableState['webhook']) { ?>
                    <?= $routableForm('webhook_delete', Text::get('ROUTABLE_ADMIN_WEBHOOK_DELETE_CONFIRM', 'Delete the webhook? Orders will only update when shoppers come back to the store.')) ?>
                        <button type="submit" class="btn btn-default"><?= $e(Text::get('ROUTABLE_ADMIN_WEBHOOK_DELETE', 'Delete')) ?></button>
                    </form>
                <?php } ?>
            </div>
        </div>

        <?php if ([] !== $routableProfiles) { ?>
            <div class="panel panel-default">
                <div class="panel-heading"><strong><?= $e(Text::get('ROUTABLE_ADMIN_ROUTING', 'Routing')) ?></strong></div>
                <div class="panel-body">
                    <?= $routableForm('save') ?>
                        <div class="form-group">
                            <label for="routing_profile"><?= $e(Text::get('ROUTABLE_ADMIN_ROUTING_PROFILE', 'Routing profile')) ?></label>
                            <?= $routableSelect('routing_profile', $routableProfiles, $routableState['routing_profile']) ?>
                        </div>
                        <div class="form-group">
                            <label for="checkout_brand"><?= $e(Text::get('ROUTABLE_ADMIN_CHECKOUT_BRAND', 'Checkout brand (payment page)')) ?></label>
                            <?= $routableSelect('checkout_brand', $routableBrands, $routableState['checkout_brand']) ?>
                        </div>
                        <button type="submit" class="btn btn-primary"><?= $e(Text::get('ROUTABLE_ADMIN_SAVE', 'Save')) ?></button>
                    </form>
                </div>
            </div>
        <?php } ?>

        <?= $routableForm('disconnect', Text::get('ROUTABLE_ADMIN_DISCONNECT_CONFIRM', 'Disconnect? The webhook is deleted and the payment method turned off.')) ?>
            <button type="submit" class="btn btn-danger"><?= $e(Text::get('ROUTABLE_ADMIN_DISCONNECT', 'Disconnect')) ?></button>
        </form>
    <?php } ?>

    <p><a href="<?= zen_href_link(FILENAME_MODULES, 'set=payment&module=routable') ?>"><?= $e(Text::get('ROUTABLE_ADMIN_MODULE_OPTIONS', 'Payment module options')) ?></a></p>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
