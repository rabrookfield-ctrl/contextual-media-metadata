<?php
/** API-key storage, access control, precedence, and disclosure checks. No API calls. */
if ( 'cli' !== PHP_SAPI ) { exit; }
define( 'ABSPATH', __DIR__ . '/' );
$options = array();
$allowed = true;
$nonce_valid = true;
$autoload = null;
$checks = 0;
class WP_Error {
    public $code;
    public function __construct( $code, ...$args ) { $this->code = $code; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action( ...$args ) {}
function get_option( $key, $default = false ) { global $options; return $options[$key] ?? $default; }
function update_option( $key, $value, $load = null ) { global $options, $autoload; $options[$key] = $value; $autoload = $load; return true; }
function delete_option( $key ) { global $options; unset( $options[$key] ); }
function current_user_can( ...$args ) { global $allowed; return $allowed; }
function wp_die( ...$args ) { throw new RuntimeException( 'denied' ); }
function check_admin_referer( $action ) { global $nonce_valid; if ( ! $nonce_valid || 'cmm_save_api_key' !== $action ) throw new RuntimeException( 'nonce' ); }
function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( $value ); }
function admin_url( $path ) { return 'https://staging.example/wp-admin/' . $path; }
function add_query_arg( $name, $value, $url ) { return $url . '&' . $name . '=' . $value; }
function wp_safe_redirect( $url ) { throw new RuntimeException( $url ); }
function esc_url( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_attr( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function wp_nonce_field( $action ) { echo '<input type="hidden" name="_wpnonce" value="test-nonce">'; }
function disabled( $condition ) { if ( $condition ) echo 'disabled'; }
function settings_fields( $group ) {}
function submit_button( ...$args ) {}
function check( $condition, $message ) { global $checks; if ( ! $condition ) { fwrite( STDERR, "FAIL: $message\n" ); exit(1); } $checks++; echo "PASS: $message\n"; }
function call_handler( $plugin ) { try { $plugin->save_api_key(); } catch ( RuntimeException $e ) { return $e->getMessage(); } return ''; }
require_once __DIR__ . '/../includes/class-cmm-ai.php';
require_once __DIR__ . '/../includes/class-cmm-plugin.php';
putenv( 'OPENAI_API_KEY' );
$plugin = new CMM_Plugin();
// Generate obvious dummy values locally. These never go to a provider.
$key = 'sk-' . str_repeat( 'x', 24 );
$env_key = 'sk-' . str_repeat( 'y', 24 );
$config_key = 'sk-' . str_repeat( 'z', 24 );
check( '' === CMM_AI::key(), 'No key is returned before configuration.' );
check( 'saved' === $plugin->store_api_key( ' ' . $key . ' ' ), 'An entered key is saved with surrounding whitespace removed.' );
check( false === $autoload, 'The key is excluded from option autoload.' );
check( $key === CMM_AI::key(), 'Generation can use a settings key.' );
check( 'unchanged' === $plugin->store_api_key( '' ) && $key === CMM_AI::key(), 'An empty field preserves the saved key.' );
foreach ( array( array('injected'), 'bad-key', "sk-bad\nheader: injected", 'sk-' . str_repeat('a', 510) ) as $bad ) {
    check( is_wp_error( $plugin->store_api_key( $bad ) ) && $key === CMM_AI::key(), 'Malformed input is rejected without changing the saved key.' );
}
$_POST = array( 'cmm_api_key' => $key, 'cmm_key_action' => 'save' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$allowed = false;
check( 'denied' === call_handler( $plugin ), 'Non-administrators cannot save keys.' );
$allowed = true;
$_SERVER['REQUEST_METHOD'] = 'GET';
check( 'denied' === call_handler( $plugin ), 'GET requests cannot change keys.' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$nonce_valid = false;
check( 'nonce' === call_handler( $plugin ), 'A missing or invalid nonce prevents changes.' );
$nonce_valid = true;
$result = call_handler( $plugin );
check( false !== strpos( $result, 'cmm_key_status=saved' ) && false === strpos( $result, $key ), 'The save redirect contains status only, never the key.' );
$_GET = array( 'cmm_key_status' => $key );
ob_start(); $plugin->page(); $html = ob_get_clean();
check( false === strpos( $html, $key ), 'Neither the saved key nor an unknown status is rendered into the page.' );
check( false !== strpos( $html, 'type="password"' ) && false !== strpos( $html, 'name="cmm_api_key" value=""' ), 'The key input is masked and always empty.' );
check( false !== strpos( $html, 'Saved in settings' ) && false !== strpos( $html, 'Remove saved API key' ), 'Saved status and removal are available without revealing the key.' );
putenv( 'OPENAI_API_KEY=' . $env_key );
check( $env_key === CMM_AI::key(), 'An environment key takes priority over the settings key.' );
check( 'server' === $plugin->store_api_key( $config_key ) && $options['cmm_openai_api_key'] === $key, 'Saving cannot silently replace a server-configured key.' );
$_POST = array( 'cmm_key_action' => 'remove' );
check( false !== strpos( call_handler( $plugin ), 'cmm_key_status=removed' ) && ! isset( $options['cmm_openai_api_key'] ), 'The Remove action deletes the database key.' );
check( $env_key === CMM_AI::key(), 'Removing the database key preserves server configuration.' );
putenv( 'OPENAI_API_KEY' );
check( '' === CMM_AI::key(), 'No database key remains after removal.' );
define( 'CMM_OPENAI_API_KEY', $config_key );
putenv( 'OPENAI_API_KEY=' . $env_key );
check( $config_key === CMM_AI::key(), 'The wp-config constant takes priority over the environment.' );
putenv( 'OPENAI_API_KEY' );
echo "\n$checks API-key checks passed. No live API requests were made.\n";
