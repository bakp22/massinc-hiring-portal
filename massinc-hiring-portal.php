<?php
/**
 * Plugin Name: MassINC Hiring Portal
 * Description: Boilerplate hiring application portal for a WordPress site. Provides jobs, candidates, applications, admin management, and Gutenberg blocks.
 * Version: 0.1.0
 * Author: Hack4Impact BU
 * License: GPL-2.0-or-later
 */

defined('ABSPATH') || exit;

define('MINC_HIRING_VERSION', '0.1.0');
define('MINC_HIRING_PATH', plugin_dir_path(__FILE__));
define('MINC_HIRING_URL', plugin_dir_url(__FILE__));

require_once MINC_HIRING_PATH . 'inc/database.php';
require_once MINC_HIRING_PATH . 'inc/permissions.php';
require_once MINC_HIRING_PATH . 'inc/Models/Model.php';
require_once MINC_HIRING_PATH . 'inc/Models/Job.php';
require_once MINC_HIRING_PATH . 'inc/Models/Candidate.php';
require_once MINC_HIRING_PATH . 'inc/Models/Application.php';
require_once MINC_HIRING_PATH . 'inc/Models/Attachment.php';
require_once MINC_HIRING_PATH . 'inc/Models/Rating.php';
require_once MINC_HIRING_PATH . 'inc/Models/Note.php';
require_once MINC_HIRING_PATH . 'inc/Attachments.php';
require_once MINC_HIRING_PATH . 'inc/notifications.php';
require_once MINC_HIRING_PATH . 'inc/StaffNames.php';
require_once MINC_HIRING_PATH . 'inc/admin.php';
require_once MINC_HIRING_PATH . 'inc/BotProtection.php';
require_once MINC_HIRING_PATH . 'inc/api.php';
require_once MINC_HIRING_PATH . 'inc/ats-view.php';
require_once MINC_HIRING_PATH . 'inc/blocks.php';

function minc_hiring_install() {
    \MassINC\Hiring\Database::create_tables();
    minc_hiring_register_roles();
}

function minc_hiring_deactivate() {
    // Cleanup if necessary
}

function minc_hiring_register_api() {
    add_action('rest_api_init', ['\MassINC\Hiring\API', 'register_routes']);
}

register_activation_hook(__FILE__, 'minc_hiring_install');
register_deactivation_hook(__FILE__, 'minc_hiring_deactivate');

add_action('plugins_loaded', function () {
    \MassINC\Hiring\Database::maybe_upgrade();
    minc_hiring_register_roles();
    minc_hiring_register_access_rules();
    \MassINC\Hiring\Notifications::init();
    minc_hiring_register_blocks();
    minc_hiring_register_admin();
    minc_hiring_register_api();
});
