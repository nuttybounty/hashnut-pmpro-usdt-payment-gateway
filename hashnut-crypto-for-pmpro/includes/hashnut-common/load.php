<?php
/**
 * HashNut shared WordPress library, version 1 — loader.
 *
 * Source of truth: plugins/wordpress-common/hashnut-common/. Each plugin ships an identical copy in
 * includes/hashnut-common/ (dev/sync-common.mjs copies it and the unit tests check the copies match).
 *
 * @package HashNut_Common
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-hashnut-wpc1-api.php';
require_once __DIR__ . '/class-hashnut-wpc1-webhook.php';
require_once __DIR__ . '/class-hashnut-wpc1-rates.php';
require_once __DIR__ . '/class-hashnut-wpc1-core.php';
