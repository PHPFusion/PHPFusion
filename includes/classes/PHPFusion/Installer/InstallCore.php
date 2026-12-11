<?php
/*-------------------------------------------------------+
| PHPFusion Content Management System
| Copyright (C) PHP Fusion Inc
| https://phpfusion.com/
+--------------------------------------------------------+
| Filename: InstallCore.php
| Author: Core Development Team
+--------------------------------------------------------+
| This program is released as free software under the
| Affero GPL license. You can redistribute it and/or
| modify it under the terms of this license which you
| can read by viewing the included agpl.txt or online
| at www.gnu.org/licenses/agpl.html. Removal of this
| copyright header is strictly prohibited without
| written permission from the original author(s).
+--------------------------------------------------------*/
namespace PHPFusion\Installer;

use Dynamics;
use PHPFusion\Installer\Steps\Introduction;
use PHPFusion\Installer\Steps\Permissions;
use PHPFusion\OutputHandler;
use PHPFusion\Installer\Steps\AdminSetup;
use PHPFusion\Installer\Steps\DatabaseSetup;
use PHPFusion\Installer\Steps\InfusionsSetup;

ini_set('display_errors', 1);

/**
 * Class InstallCore
 *
 * @package PHPFusion\Installer
 */
class InstallCore extends Infusions {

    const MODE_INSTALL = 'install';
    const MODE_UPGRADE = 'upgrade';
    const MODE_RECOVERY = 'recovery';

    const STEP_INTRO = 1;
    const STEP_PERMISSIONS = 2;
    const STEP_DB_SETTINGS_FORM = 3;
    const STEP_DB_SETTINGS_SAVE = 4;
    const STEP_PRIMARY_ADMIN_FORM = '5';   //must be between quotation marks because of implicit type conversion
    const STEP_PRIMARY_ADMIN_SAVE = '5';
    const STEP_INFUSIONS = 6;
    const STEP_SETUP_COMPLETE = 7;
    const STEP_EXIT = 8;
    const STEP_TRANSFER = 9;
    const BUILD_VERSION = '10.00.00';
    const INSTALLER_ALGO = 'sha256';
    const USER_RIGHTS_SA = 'AD.AINT.APWR.B.BB.C.CP.DB.ERRO.FM.I.IM.IP.LANG.M.MAIL.MI.P.PI.PL.ROB.S1.S2.S4.S6.S7.S9.S12.SB.SL.SM.SOC.TS.U.UF.UG.UL';
    protected static $locale = [];
    protected static $localeset = 'English';
    protected static $allow_delete = FALSE;
    protected static $installer_mode = self::MODE_INSTALL;
    /*
     * next can be STEP_PERMISSIONS;
     * back can be STEP_INTRODUCTION;
     * @var array
     */
    protected static $step = [
        //  'next' => FALSE,
        //  'previous' => FALSE,
    ];

    protected static $connection = [
        'db_host'         => '',
        'db_port'         => '',
        'db_user'         => NULL,
        'db_pass'         => NULL,
        'db_name'         => NULL,
        'db_prefix'       => NULL,
        'cookie_prefix'   => NULL,
        'secret_key_salt' => NULL,
        'secret_key'      => NULL,
        'recovery_key'    => NULL,
        'db_driver'       => NULL
    ];

    protected static $site_data = [
        'sitename'          => '',
        'siteemail'         => '',
        'enabled_languages' => '',
        'siteusername'      => '',
        'site_location'     => ''
    ];

    protected static $user_data = [
        'user_name'       => '',
        'user_email'      => '',
        'user_timezone'   => '',
        'password1'       => '',
        'password2'       => '',
        'admin_password1' => '',
        'admin_password2' => '',
    ];

    /*
     * Verify the requirements that allows you to run the installer before boot up.
     * Due to the support for PHPFusion 9 in many uses of empty() as a condition
     * and being counterproductive in fixing low end php version deprecated codes /e,
     * no oPCache, and other problems, using PHPFusion 9 is not going to be allowed
     * entirely.
     */
    protected static $locale_files = [];
    protected static $document;

    /*
     * Defining the steps and ensure that there are no field left blank
     */
    private static $setup_instance = NULL;

    /*
     * Accessors and Mutators method implementation of the base of
     * installer and subsequently to replace on output.
     */
    private static $config = [];

    protected function __construct() {
    }

    /**
     * @return null|static
     */
    public static function getInstallInstance() {
        $settings = fusion_get_settings();

        if (self::$setup_instance == NULL) {

            session_start();

            self::$setup_instance = new static();

            self::guardInstallerAccess();

            // ALWAYS reset config to config_temp.php, after authorization.
            if (file_exists(BASEDIR.'config.php')) {
                @rename(BASEDIR.'config.php', BASEDIR.'config_temp.php');
                @chmod(BASEDIR.'config_temp.php', 0755);
                maintenance_mode();
            }

            self::resolveInstallerMode();

            //require_once BASEDIR.'includes/autoloader.php';
            require_once DB_HANDLERS."all_functions_include.php";
            require_once BASEDIR."includes/defender.php";
            require_once BASEDIR.'includes/dynamics.php';

            Dynamics::getInstance();

            self::installerStep();
            self::verifyRequirements();

            define('iMEMBER', FALSE);
            define("FUSION_QUERY", isset($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : "");
            define("FUSION_SELF", basename($_SERVER['PHP_SELF']));
            define("FUSION_ROOT", '');
            define("FUSION_REQUEST", isset($_SERVER['REQUEST_URI']) && $_SERVER['REQUEST_URI'] != "" ? $_SERVER['REQUEST_URI'] : $_SERVER['SCRIPT_NAME']);

            self::$localeset = filter_input(INPUT_GET, 'localeset') ?: (isset($settings['locale']) ? $settings['locale'] : 'English');
            define('LANGUAGE', is_dir(LOCALE.self::$localeset) ? self::$localeset : 'English');
            define("LOCALESET", LANGUAGE."/");
            self::$locale = fusion_get_locale('', [LOCALE.LOCALESET."global.php", LOCALE.LOCALESET."setup.php"]);
            self::$locale_files = fusion_get_detected_languages();

            self::detectSystemUpgrade();

            // set timezone for PDO
            date_default_timezone_set('Europe/London');

        }

        return self::$setup_instance;
    }

    /**
     * Generate a new installer recovery key.
     *
     * @return string
     */
    public static function createRecoveryKey() {
        return bin2hex(random_bytes(32));
    }

    /**
     * Read the recovery key from config_recovery.php.
     *
     * The key file returns a string instead of defining constants, so it can be
     * inspected without loading the application configuration or its constants.
     *
     * @return string|null
     */
    public static function getRecoveryKey() {
        static $key = FALSE;

        if ($key !== FALSE) {
            return $key;
        }

        $file = BASEDIR.'config_recovery.php';
        if (!is_file($file)) {
            $key = NULL;
            return $key;
        }

        $value = include $file;
        $value = is_string($value) ? strtolower($value) : '';
        $key = preg_match('/\A[a-f0-9]{64}\z/', $value) ? $value : NULL;

        return $key;
    }

    /**
     * Require an out-of-band recovery key before touching an installed site.
     */
    private static function guardInstallerAccess() {
        if (!file_exists(BASEDIR.'config.php') && !file_exists(BASEDIR.'config_temp.php')) {
            return;
        }

        if (!empty($_SESSION['installer_recovery_ok'])) {
            return;
        }

        $key = self::getRecoveryKey();
        $provided = isset($_POST['recovery_key']) && is_string($_POST['recovery_key']) ? strtolower($_POST['recovery_key']) : '';

        if ($key !== NULL && $provided !== '' && hash_equals($key, $provided)) {
            $_SESSION['installer_recovery_ok'] = TRUE;
            if (!headers_sent()) {
                $target = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : 'install.php';
                $target = str_replace(["\r", "\n"], '', $target);
                header('Location: '.$target, TRUE, 303);
                exit;
            }
            return;
        }

        self::renderRecoveryLock($key !== NULL, $provided !== '');
    }

    /**
     * Render a minimal 403 page without loading the application theme.
     *
     * @param bool $has_key
     * @param bool $attempted
     */
    private static function renderRecoveryLock($has_key, $attempted) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');

        $action = htmlspecialchars(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : 'install.php', ENT_QUOTES, 'UTF-8');

        $body = '<!doctype html><html lang="en"><head><meta charset="utf-8">';
        $body .= '<meta name="viewport" content="width=device-width, initial-scale=1">';
        $body .= '<title>PHPFusion installer recovery locked</title>';
        $body .= '<style>body{background:#0c1110;color:#e2e6dc;font:16px/1.6 monospace;margin:0;padding:10vh 8vw}';
        $body .= 'main{max-width:720px;margin:auto}h1{color:#c7ff31;font-size:28px}';
        $body .= 'code{background:#18201b;padding:2px 5px;border-radius:3px}';
        $body .= 'input{width:100%;padding:12px;background:#0c1110;border:1px solid #344136;color:#e2e6dc;font:inherit;margin:12px 0}';
        $body .= 'button{padding:12px 20px;background:#c7ff31;border:0;color:#081006;font-weight:700;cursor:pointer}';
        $body .= '.error{color:#ff6a6a}</style></head><body><main>';
        $body .= '<h1>Recovery is locked</h1>';

        if ($has_key) {
            $body .= '<p>This site is already installed. Enter the recovery key stored in <code>config_recovery.php</code> to continue.</p>';
            if ($attempted) {
                $body .= '<p class="error">The recovery key was not valid.</p>';
            }
            $body .= '<form method="post" action="'.$action.'">';
            $body .= '<label for="recovery_key">Recovery key</label>';
            $body .= '<input id="recovery_key" name="recovery_key" type="password" autocomplete="off" autofocus>';
            $body .= '<button type="submit">Unlock installer</button></form>';
        } else {
            $body .= '<p>This site is already installed, but no recovery key file was found. The installer will not rename <code>config.php</code> or enable maintenance mode without it.</p>';
            $body .= '<p>To enable recovery, create <code>config_recovery.php</code> in the PHPFusion root containing a 64-character hexadecimal key:</p>';
            $body .= '<pre><code>&lt;?php return \'&lt;64 hex characters&gt;\';</code></pre>';
            $body .= '<p>Or restore <code>config.php</code> from a trusted backup and remove this installer from the web root.</p>';
        }

        $body .= '</main></body></html>';
        echo $body;
        exit;
    }

    /**
     * Set the current installer steps.
     *
     * @param string $step
     */
    protected static function installerStep($step = 'auto') {
        if (isset($_GET['session'])) {
            $_SESSION['step'] = $_GET['session'];
        }
        if ($step == 'auto') {
            if (!defined('INSTALLATION_STEP')) {
                $_SESSION['step'] = (!isset($_SESSION['step']) ? self::STEP_INTRO : $_SESSION['step']);
                // current session
                if (isset($_POST['infuse']) || isset($_POST['defuse'])) {
                    $_SESSION['step'] = self::STEP_INFUSIONS;
                } else if (isset($_POST['step'])) {
                    $_SESSION['step'] = $_POST['step'];
                }
                define('INSTALLATION_STEP', $_SESSION['step']);
            }
        } else {
            $_SESSION['step'] = $step;
        }
    }

    /**
     * Resolve the installer mode once and keep it stable across step posts.
     */
    private static function resolveInstallerMode(): void {
        $requested_mode = isset($_GET['mode']) ? strtolower(trim((string)$_GET['mode'])) : '';
        $allowed_modes = [self::MODE_INSTALL, self::MODE_UPGRADE, self::MODE_RECOVERY];

        if (in_array($requested_mode, $allowed_modes, TRUE)) {
            self::$installer_mode = $requested_mode;
            $_SESSION['installer_mode'] = $requested_mode;
        } else if (!empty($_SESSION['installer_mode']) && in_array($_SESSION['installer_mode'], $allowed_modes, TRUE)) {
            self::$installer_mode = $_SESSION['installer_mode'];
        }
    }

    protected static function setInstallerMode(string $mode): void {
        if (in_array($mode, [self::MODE_INSTALL, self::MODE_UPGRADE, self::MODE_RECOVERY], TRUE)) {
            self::$installer_mode = $mode;
            $_SESSION['installer_mode'] = $mode;
        }
    }

    public static function getInstallerMode(): string {
        return self::$installer_mode;
    }

    public static function isRecoveryMode(): bool {
        return self::$installer_mode === self::MODE_RECOVERY;
    }

    public static function isUpgradeMode(): bool {
        return self::$installer_mode === self::MODE_UPGRADE || isset($_GET['upgrade']);
    }

    protected static function installerUrl(array $parameters = []): string {
        $parameters += [
            'localeset' => LANGUAGE,
            'mode'      => self::$installer_mode,
        ];

        return FUSION_SELF.'?'.http_build_query($parameters);
    }

    /**
     * Check the server minimum requirements
     */
    private static function verifyRequirements() {
        if (version_compare(PHP_VERSION, '5.5.9') < 0) {
            print self::$locale['setup_0006'];
            exit;
        }
        if (function_exists('opcache_get_status') && opcache_get_status()['opcache_enabled'] && !ini_get('opcache.save_comments')) {
            print self::$locale['setup_0007'];
            exit();
        }
    }

    /**
     * Detect system upgrade
     */
    private static function detectSystemUpgrade() {

        // Read the config_temp.php
        self::setEmptyPrefix();

        if (self::$connection = self::fusionGetConfig(BASEDIR.'config_temp.php')) {

            if (empty(self::$connection['db_driver'])) {
                self::$connection['db_driver'] = FALSE;
            }

            require_once(INCLUDES.'multisite_include.php');

            $validation = Requirements::getSystemValidation();

            $version = fusion_get_settings('version');

            if (!empty($version)) {
                if (isset($validation[3])) {
                    if (version_compare(self::BUILD_VERSION, $version, ">")) {
                        $_GET['upgrade'] = TRUE;
                        if (!self::isRecoveryMode()) {
                            self::setInstallerMode(self::MODE_UPGRADE);
                        }
                        if (!defined('COOKIE_PREFIX') && !empty(self::$connection['COOKIE_PREFIX'])) {
                            define('COOKIE_PREFIX', self::$connection['COOKIE_PREFIX']);
                        }
                        if (!defined('DB_PREFIX') && !empty(self::$connection['DB_PREFIX'])) {
                            define('DB_PREFIX', self::$connection['DB_PREFIX']);
                        }
                        //self::set_empty_prefix();
                    }
                }
            }
        }
    }

    /**
     * Set empty prefix
     */
    protected static function setEmptyPrefix() {

        $default_init = [
            'db_host'       => '',
            'db_port'       => '',
            'db_name'       => '',
            'db_user'       => '',
            'db_pass'       => '',
            'db_prefix'     => '',
            'cookie_prefix' => '',
            'recovery_key'  => '',
        ];

        if (is_file(BASEDIR.'config_temp.php') && filesize(BASEDIR.'config_temp.php') > 0) { // config_temp might be blank
            self::$connection = self::fusionGetConfig(BASEDIR."config_temp.php"); // All fields must be not empty
        }

        self::$connection = self::$connection + $default_init;

        if (empty(self::$connection['db_prefix'])) {
            self::$connection['db_prefix'] = 'fusion'.self::createRandomPrefix().'_';
        }

        if (empty(self::$connection['cookie_prefix'])) {
            self::$connection['cookie_prefix'] = 'fusion'.self::createRandomPrefix().'_';
        }

        if (empty(self::$connection['secret_key'])) {
            self::$connection['secret_key'] = self::createRandomPrefix(32);
        }

        if (empty(self::$connection['secret_key_salt']) && !defined('SECRET_KEY_SALT')) {
            self::$connection['secret_key_salt'] = self::createRandomPrefix(32);
        }

        if (empty(self::$connection['recovery_key'])) {
            $existing_key = self::getRecoveryKey();
            self::$connection['recovery_key'] = $existing_key !== NULL ? $existing_key : self::createRecoveryKey();
        }
    }

    /**
     * @param string $config_path
     *
     * @return array
     */
    public static function fusionGetConfig($config_path) {
        if (empty(self::$config) && is_file($config_path) && filesize($config_path) > 0) {
            include $config_path;
            $default_path = [];
            if (isset($db_host)) {
                $default_path['db_host'] = $db_host;
            }
            if (isset($db_port)) {
                $default_path['db_port'] = $db_port;
            }
            if (isset($db_user)) {
                $default_path['db_user'] = $db_user;
            }
            if (isset($db_pass)) {
                $default_path['db_pass'] = $db_pass;
            }
            if (isset($db_name)) {
                $default_path['db_name'] = $db_name;
            }
            if (isset($db_prefix)) {
                $default_path['db_prefix'] = $db_prefix;
            }
            if (isset($db_driver)) {
                $default_path['db_driver'] = $db_driver;
            }
            if (defined('DB_PREFIX')) {
                $default_path['DB_PREFIX'] = DB_PREFIX;
            }
            if (defined('COOKIE_PREFIX')) {
                $default_path['COOKIE_PREFIX'] = COOKIE_PREFIX;
            }
            if (defined('SECRET_KEY')) {
                $default_path['SECRET_KEY'] = SECRET_KEY;
            }
            if (defined('SECRET_KEY_SALT')) {
                $default_path['SECRET_KEY_SALT'] = SECRET_KEY_SALT;
            }
            if (($recovery_key = self::getRecoveryKey()) !== NULL) {
                $default_path['recovery_key'] = $recovery_key;
            } elseif (defined('RECOVERY_KEY')) {
                $default_path['recovery_key'] = RECOVERY_KEY;
            }
            self::$config = $default_path;
        }

        return self::$config;
    }

    /**
     * @param int $length
     *
     * @return string
     */
    public static function createRandomPrefix($length = 5) {
        $chars = ["abcdefghijklmnpqrstuvwxyz", "123456789"];
        $count = [(strlen($chars[0]) - 1), (strlen($chars[1]) - 1)];
        $prefix = "";
        for ($i = 0; $i < $length; $i++) {
            $type = mt_rand(0, 1);
            $prefix .= substr($chars[$type], mt_rand(0, $count[$type]), 1);
        }

        return $prefix;
    }

    /**
     * Install PHPFusion
     */
    public function installPhpfusion() {
        $current_content = $this->getInstallerContent();
        $content = Console::getConsoleInstance()->getView($current_content);
        echo strtr(Console::getConsoleInstance()->getLayout(), ['{%content%}' => $content]);
    }

    /**
     * @return false|string|null
     */
    private function getInstallerContent() {

        OutputHandler::addToJQuery("
            $('form').change(function() {
                window.onbeforeunload = function() {
                    return true;
                }
                $(':button').bind('click', function() {
                    window.onbeforeunload = null;
                });
            });
        ");
        // Instead of using INSTALLATION STEP, we let each file control
        switch (INSTALLATION_STEP) {
            case self::STEP_INTRO:
            default:
                return Introduction::servePage()->view();
                break;
            case self::STEP_PERMISSIONS:
                return Permissions::servePage()->view();
                break;
            case self::STEP_DB_SETTINGS_SAVE:
            case self::STEP_DB_SETTINGS_FORM:
                return DatabaseSetup::servePage()->view();
                break;
            case self::STEP_TRANSFER:
            case self::STEP_PRIMARY_ADMIN_SAVE:
            case self::STEP_PRIMARY_ADMIN_FORM:
                return AdminSetup::servePage()->view();
                break;
            case self::STEP_INFUSIONS:
                return InfusionsSetup::servePage()->view();
                break;
            case self::STEP_SETUP_COMPLETE:
            case self::STEP_EXIT:
                if (file_exists(BASEDIR.'config_temp.php')) {
                    @rename(BASEDIR.'config_temp.php', BASEDIR.'config.php');
                    @chmod(BASEDIR.'config.php', 0644);
                }
                maintenance_mode(FALSE);
                unset($_SESSION['step']);
                unset($_SESSION['installer_mode']);
                unset($_SESSION['installer_recovery_ok']);
                redirect(BASEDIR.'index.php');
                break;
        }

        return FALSE;
    }

    /**
     * @return static
     */
    protected static function servePage() {
        if (empty(self::$document)) {
            self::$document = new static();
        }

        return self::$document;
    }

    /**
     * Installer system checks
     * Redirect to step 1 if the database has been intentionally dropped during the installation.
     */
    protected function tableCheck() {
        if (!empty(self::$connection['db_name'])) {
            $result = dbquery("SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema='".self::$connection['db_name']."' AND TABLE_NAME='".DB_USERS."'");
            if (dbrows($result)) {
                return TRUE;
            } else {
                $_SESSION['step'] = 1;
                redirect(FUSION_REQUEST);
            }
        }
        return FALSE;
    }

    private function __clone() {
    }
}
