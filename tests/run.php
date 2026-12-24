<?php
/** Isolated behavior checks; no WordPress installation or API key required. */
if ( 'cli' !== PHP_SAPI ) { exit; }
define( 'ABSPATH', __DIR__ . '/' );
define( 'CMM_VERSION', '0.1.0' );
$posts = array();
$meta = array();
$options = array();
$files = array();
$block_fixtures = array();
$checks = 0;

class WP_Error {
    public $code;
    public $message;
    public function __construct( $code, $message = '', $data = null ) { $this->code = $code; $this->message = $message; }
}
class Request {
    private $params;
    public function __construct( $params ) { $this->params = $params; }
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
}
function add_action( ...$args ) {}
function get_post_types( $args ) { return array( 'post', 'page', 'attachment' ); }
function absint( $value ) { return abs( (int) $value ); }
function get_post( $id ) { global $posts; return isset( $posts[ $id ] ) ? clone $posts[ $id ] : null; }
function get_attached_file( $id ) { global $files; return $files[ $id ] ?? ''; }
function wp_get_original_image_path( $id ) { return get_attached_file( $id ); }
function wp_strip_all_tags( $text, $breaks = false ) { return strip_tags( $text ); }
function strip_shortcodes( $text ) { return preg_replace( '/\[[^\]]+\]/', '', $text ); }
function parse_blocks( $text ) { global $block_fixtures; return $block_fixtures[ $text ] ?? array(); }
function get_shortcode_regex( $tags ) { return '(?!)'; } // Gallery parsing needs WordPress integration QA.
function attachment_url_to_postid( $url ) { return 'https://example.test/wp-content/uploads/forest.jpg' === $url ? 71 : 0; }
function home_url( $path ) { return 'https://example.test' . $path; }
function is_ssl() { return true; }
function current_user_can( ...$args ) { return true; }
function wp_attachment_is_image( $id ) { return 'attachment' === ( get_post( $id )->post_type ?? '' ); }
function is_wp_error( $result ) { return $result instanceof WP_Error; }
function clean_post_cache( $id ) {}
function sanitize_text_field( $text ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ); }
function sanitize_textarea_field( $text ) { return trim( strip_tags( $text ) ); }
function get_current_user_id() { return 1; }
function get_post_meta( $id, $key, $single = true ) { global $meta; return $meta[ $id ][ $key ] ?? ''; }
function update_post_meta( $id, $key, $value ) { global $meta; $meta[ $id ][ $key ] = unslash_recursive( $value ); return true; }
function delete_post_meta( $id, $key ) { global $meta; unset( $meta[ $id ][ $key ] ); }
function get_option( $key, $default = false ) { global $options; return $options[ $key ] ?? $default; }
function add_option( $key, $value, $unused = '', $autoload = false ) { global $options; if ( isset( $options[ $key ] ) ) return false; $options[ $key ] = $value; return true; }
function delete_option( $key ) { global $options; unset( $options[ $key ] ); }
function wp_slash( $value ) { return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value ); }
function unslash_recursive( $value ) { return is_array( $value ) ? array_map( 'unslash_recursive', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
function wp_update_post( $update, $return_error = false ) {
    global $posts;
    $update = unslash_recursive( $update );
    foreach ( $update as $field => $value ) if ( 'ID' !== $field ) $posts[ $update['ID'] ]->$field = $value;
    return $update['ID'];
}
function wp_json_encode( $value ) { return json_encode( $value ); }
function check( $condition, $message ) {
    global $checks;
    if ( ! $condition ) { fwrite( STDERR, "FAIL: $message\n" ); exit( 1 ); }
    $checks++;
    echo "PASS: $message\n";
}
function image( $title, $description ) {
    return (object) array( 'ID' => 17, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => $title,
        'post_content' => $description, 'post_excerpt' => 'A caption specific to its post.' );
}

require_once __DIR__ . '/../includes/class-cmm-index.php';
require_once __DIR__ . '/../includes/class-cmm-ai.php';
require_once __DIR__ . '/../includes/class-cmm-plugin.php';

$files[17] = '/uploads/IMG_1234-scaled.jpg';
check( array( 'title', 'description' ) === CMM_Plugin::missing( image( '', '' ), false ), 'Both blank fields qualify.' );
check( array( 'description' ) === CMM_Plugin::missing( image( 'A quiet forest', '' ), true ), 'A supplied title is preserved.' );
check( array( 'title' ) === CMM_Plugin::missing( image( '', 'Existing description.' ), false ), 'A supplied description is preserved.' );
check( array() === CMM_Plugin::missing( image( 'A quiet forest', 'A tree-lined trail.' ), true ), 'Complete metadata is skipped.' );
check( array( 'description' ) === CMM_Plugin::missing( image( 'IMG_1234', '' ), false ), 'Filename heuristic is opt-in.' );
check( array( 'title', 'description' ) === CMM_Plugin::missing( image( 'IMG 1234', '<p> </p>' ), true ), 'Filename heuristic handles spaces and scaled files.' );

// Regression: the reported camera filename includes its extension in the title.
$files[17] = '/uploads/20191130_080935.jpg';
check( array( 'title', 'description' ) === CMM_Plugin::missing( image( '20191130_080935.jpg', '' ), true ), 'The reported .jpg title qualifies when filename matching is enabled.' );
check( array( 'description' ) === CMM_Plugin::missing( image( '20191130_080935.jpg', '' ), false ), 'Extension-bearing filename titles remain opt-in.' );
foreach ( array( 'JPG', 'jpeg', 'png', 'webp', 'avif', 'heic' ) as $ext ) {
    $files[17] = '/uploads/IMG_1234-scaled-rotated.' . $ext;
    check( array( 'title' ) === CMM_Plugin::missing( image( 'IMG_1234.' . $ext, 'Keep description.' ), true ), 'Extension and image transformations match: ' . $ext );
}
check( array() === CMM_Plugin::missing( image( 'A forest photographed on IMG_1234.JPG', 'Keep description.' ), true ), 'A human title containing a filename is preserved.' );
check( array() === CMM_Plugin::missing( image( 'IMG_1234.notes', 'Keep description.' ), true ), 'Unrecognized dotted title endings are preserved.' );
$files[17] = '/uploads/IMG_1234-scaled.jpg';

// Exact additional live examples: previously applied descriptions must remain intact.
foreach ( array(
    array( '20250116_063358', '/uploads/20250116_063358-1.png' ),
    array( 'Camera FV-5', '/uploads/dsc_0106.jpg' ),
    array( 'full_size-_DSC7048', '/uploads/full_size-_dsc7048-1-edited.jpg' ),
    array( 'twitter-_DSC0128-Enhanced-NR', '/uploads/twitter-_dsc0128-enhanced-nr-1.jpg' ),
    array( 'Image 2021993546199314708-1', '/uploads/HA-QZYXbsAcX8x3.jpg' ),
) as $fixture ) {
    $files[17] = $fixture[1];
    check( array( 'title' ) === CMM_Plugin::missing( image( $fixture[0], 'Previously applied description.' ), true ), 'Reported generated title qualifies while preserving its description: ' . $fixture[0] );
    check( array() === CMM_Plugin::missing( image( $fixture[0], 'Previously applied description.' ), false ), 'Expanded matching remains opt-in: ' . $fixture[0] );
}
$files[17] = '/uploads/forest-2-e1745862312345-300x200.jpg';
check( array( 'title' ) === CMM_Plugin::missing( image( 'forest', 'Keep description.' ), true ), 'Collision, editor timestamp and image size suffixes can be combined.' );
check( array() === CMM_Plugin::missing( image( 'forest-3', 'Keep description.' ), true ), 'A different numbered title does not match the file collision suffix.' );
foreach ( array( 'Camera FV-5 at Thorn Creek', 'Camera obscura', 'Image 2026', 'Image 1234567890 at the gallery', 'A quiet forest' ) as $title ) {
    check( array() === CMM_Plugin::missing( image( $title, 'Keep description.' ), true ), 'Human title is preserved: ' . $title );
}
$files[17] = '/uploads/IMG_1234-scaled.jpg';

$valid = array( 'title' => 'A forest trail', 'description' => 'Trees frame a narrow path.', 'review_note' => '' );
$response = array( 'status' => 'completed', 'output' => array(
    array( 'type' => 'reasoning', 'summary' => array() ),
    array( 'type' => 'message', 'content' => array( array( 'type' => 'output_text', 'text' => json_encode( $valid ) ) ) ),
) );
check( $valid === CMM_AI::parse( $response ), 'Response parser reads output messages after reasoning items.' );
$incomplete = $response; $incomplete['status'] = 'incomplete';
check( is_wp_error( CMM_AI::parse( $incomplete ) ), 'Incomplete API results are rejected.' );
$refusal = $response; $refusal['output'][1]['content'] = array( array( 'type' => 'refusal', 'refusal' => 'No' ) );
check( is_wp_error( CMM_AI::parse( $refusal ) ), 'Refusals cannot become metadata.' );
$malformed = $response; $malformed['output'][1]['content'][0]['text'] = '{not json';
check( is_wp_error( CMM_AI::parse( $malformed ) ), 'Malformed JSON cannot become metadata.' );
$long = $response; $long['output'][1]['content'][0]['text'] = json_encode( array_merge( $valid, array( 'title' => str_repeat( 'a', 161 ) ) ) );
check( is_wp_error( CMM_AI::parse( $long ) ), 'Oversized output is rejected.' );

check( array( 71 ) === CMM_Index::references( '<img src="https://example.test/wp-content/uploads/forest-300x200.jpg">', 3 ), 'Classic resized images resolve to a local attachment.' );
check( array( 71 ) === CMM_Index::references( '<img class="wp-image-71" src="https://example.test/wp-content/uploads/forest.jpg">', 3 ), 'Duplicate image references are collapsed.' );
check( array() === CMM_Index::references( '<p>wp-image-71</p><a href="https://example.test/wp-content/uploads/forest.jpg">Link</a>', 3 ), 'Text mentions and ordinary links are not counted as image uses.' );
$block_fixtures['nested'] = array( array( 'blockName' => 'core/group', 'attrs' => array(), 'innerBlocks' => array(
    array( 'blockName' => 'core/image', 'attrs' => array( 'id' => 71 ) ),
    array( 'blockName' => 'core/cover', 'attrs' => array( 'id' => 72, 'backgroundType' => 'video' ) ),
    array( 'blockName' => 'core/media-text', 'attrs' => array( 'mediaId' => 73, 'mediaType' => 'image' ) ),
) ) );
check( array( 71, 73 ) === CMM_Index::references( 'nested', 3 ), 'Nested image blocks count; video cover IDs do not.' );
$posts[90] = (object) array( 'ID' => 90, 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_password' => '', 'post_content' => 'cycle' );
$block_fixtures['cycle'] = array( array( 'blockName' => 'core/block', 'attrs' => array( 'ref' => 90 ) ), array( 'blockName' => 'core/image', 'attrs' => array( 'id' => 71 ) ) );
check( array( 71 ) === CMM_Index::references( 'cycle', 3 ), 'Cycles in synced blocks terminate safely.' );
$public = (object) array( 'post_type' => 'post', 'post_status' => 'publish', 'post_password' => '' );
check( CMM_Index::eligible( $public ), 'Published public posts are eligible.' );
$private = clone $public; $private->post_status = 'private';
check( ! CMM_Index::eligible( $private ), 'Private posts are excluded.' );
$protected = clone $public; $protected->post_password = str_repeat( 'p', 8 );
check( ! CMM_Index::eligible( $protected ), 'Password-protected posts are excluded.' );

$plugin = new CMM_Plugin();
$posts[17] = image( 'A human title', '' );
$meta[17]['_wp_attachment_image_alt'] = 'Existing contextual alternative text';
$meta[17]['_cmm_suggestion'] = array( 'baseline' => array( 'title' => 'A human title', 'description' => '' ), 'targets' => array( 'description' ) );
$result = $plugin->apply( new Request( array( 'id' => 17, 'title' => 'Unwanted replacement', 'description' => "A hiker's path beside C:\\woods." ) ) );
check( ! is_wp_error( $result ), 'Reviewed metadata can be applied.' );
check( 'A human title' === $posts[17]->post_title, 'Apply cannot replace a non-target title.' );
check( "A hiker's path beside C:\\woods." === $posts[17]->post_content, 'Quotes and backslashes survive WordPress-style slashing.' );
check( 'A caption specific to its post.' === $posts[17]->post_excerpt, 'Caption is unchanged by Apply.' );
check( 'Existing contextual alternative text' === $meta[17]['_wp_attachment_image_alt'], 'Alt text is unchanged by Apply.' );
check( ! isset( $meta[17]['_cmm_suggestion'] ), 'Applied suggestion is consumed.' );
$posts[17]->post_content = 'A later manual edit.';
check( is_wp_error( $plugin->undo( new Request( array( 'id' => 17 ) ) ) ), 'Undo refuses to overwrite a later manual edit.' );
check( 'A later manual edit.' === $posts[17]->post_content, 'A rejected undo preserves manual work.' );
$posts[17]->post_content = "A hiker's path beside C:\\woods.";
$posts[17]->post_title = 'A later title edit';
check( ! is_wp_error( $plugin->undo( new Request( array( 'id' => 17 ) ) ) ), 'Undo restores only fields the plugin changed.' );
check( '' === $posts[17]->post_content && 'A later title edit' === $posts[17]->post_title, 'Undo preserves edits to an unrelated title.' );
check( 'A caption specific to its post.' === $posts[17]->post_excerpt && 'Existing contextual alternative text' === $meta[17]['_wp_attachment_image_alt'], 'Undo also leaves caption and alt text alone.' );
$meta[17]['_cmm_suggestion'] = array( 'baseline' => array( 'title' => 'Old title', 'description' => '' ), 'targets' => array( 'description' ) );
check( is_wp_error( $plugin->apply( new Request( array( 'id' => 17, 'description' => 'Generated text' ) ) ) ), 'Apply rejects suggestions after metadata changes.' );
check( '' === $posts[17]->post_content, 'Rejected stale suggestion does not modify metadata.' );
$options['cmm_lock_17'] = (string) time();
check( is_wp_error( $plugin->undo( new Request( array( 'id' => 17 ) ) ) ), 'Overlapping operations on an image are blocked.' );
// Placeholder titles must qualify even when filename guessing is off.
unset( $options['cmm_lock_17'] );
check( array( 'title', 'description' ) === CMM_Plugin::missing( image( 'Placeholder Image', '' ), false ), 'Placeholder Image qualifies for title generation.' );
check( array( 'title' ) === CMM_Plugin::missing( image( "  PLACEHOLDER   IMAGE  ", 'Keep this description.' ), false ), 'Placeholder matching tolerates case and spaces while preserving a description.' );
check( array() === CMM_Plugin::missing( image( 'Placeholder Image at the Gallery', 'Keep this description.' ), false ), 'A longer human title containing the phrase is preserved.' );
$posts[17] = image( 'Placeholder Image', '' );
$cached = array( 'title' => 'A mountain lake beneath clouds', 'description' => 'Mountains surround a lake.',
    'baseline' => array( 'title' => 'Placeholder Image', 'description' => '' ), 'targets' => array( 'description' ), 'source_hash' => 'fixture' );
$reused = CMM_Plugin::reuse_suggestion( $cached, $posts[17], array( 'title', 'description' ), 'fixture' );
check( $reused['title'] === $cached['title'] && array( 'title', 'description' ) === $reused['targets'], 'Previously paid title output is reused when a placeholder becomes a target.' );
check( null === CMM_Plugin::reuse_suggestion( $cached, $posts[17], array( 'title' ), 'changed' ), 'Changed post context prevents reuse.' );
$changed = clone $posts[17]; $changed->post_title = 'A manual edit';
check( null === CMM_Plugin::reuse_suggestion( $cached, $changed, array( 'description' ), 'fixture' ), 'Changed metadata prevents reuse.' );
$meta[17]['_cmm_suggestion'] = $reused;
check( ! is_wp_error( $plugin->apply( new Request( array( 'id' => 17, 'title' => $reused['title'], 'description' => $reused['description'] ) ) ) ), 'A reused suggestion applies both placeholder title and description.' );
check( 'A mountain lake beneath clouds' === $posts[17]->post_title, 'The placeholder is replaced by the generated title.' );
check( ! is_wp_error( $plugin->undo( new Request( array( 'id' => 17 ) ) ) ) && 'Placeholder Image' === $posts[17]->post_title && '' === $posts[17]->post_content, 'Undo restores both original placeholder fields.' );
check( 'A caption specific to its post.' === $posts[17]->post_excerpt && 'Existing contextual alternative text' === $meta[17]['_wp_attachment_image_alt'], 'Placeholder Apply and Undo preserve captions and alt text.' );
// Replacing only a missed title must preserve the applied description and Undo.
$posts[17] = image( 'Camera FV-5', 'Previously applied description.' );
$meta[17]['_cmm_suggestion'] = array( 'baseline' => array( 'title' => 'Camera FV-5', 'description' => 'Previously applied description.' ), 'targets' => array( 'title' ) );
check( ! is_wp_error( $plugin->apply( new Request( array( 'id' => 17, 'title' => 'Frost on a branch in Thorn Creek', 'description' => 'Do not replace this.' ) ) ) ), 'A title-only correction can be applied.' );
check( 'Frost on a branch in Thorn Creek' === $posts[17]->post_title && 'Previously applied description.' === $posts[17]->post_content, 'Title-only correction preserves the previously applied description.' );
check( ! is_wp_error( $plugin->undo( new Request( array( 'id' => 17 ) ) ) ) && 'Camera FV-5' === $posts[17]->post_title && 'Previously applied description.' === $posts[17]->post_content, 'Undo of a title correction also preserves the applied description.' );
// Exercise the scan-card cache migration and its Apply lock.
class CacheTestDB {
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public function prepare( ...$args ) { return ''; }
    public function get_col( ...$args ) { return array(); }
}
function wp_get_attachment_image_url( ...$args ) { return 'https://example.test/image.jpg'; }
function get_edit_post_link( ...$args ) { return 'https://example.test/edit'; }
$wpdb = new CacheTestDB();
$posts[17] = image( 'Placeholder Image', '' );
$posts[17]->post_mime_type = 'image/jpeg';
$cached['source_hash'] = hash( 'sha256', json_encode( array( 'gpt-4.1-mini', 'English' ) ) );
$meta[17]['_cmm_suggestion'] = $cached;
$item_method = new ReflectionMethod( 'CMM_Plugin', 'item' );
if ( PHP_VERSION_ID < 80100 ) { $item_method->setAccessible( true ); }
$card = $item_method->invoke( $plugin, $posts[17], array( 'title', 'description' ) );
check( $card['suggestion']['title'] === $cached['title'] && $meta[17]['_cmm_suggestion']['targets'] === array( 'title', 'description' ), 'A rescan exposes and stores the already-paid placeholder title for Apply.' );
$meta[17]['_cmm_suggestion'] = $cached;
$options['cmm_lock_17'] = (string) time();
$card = $item_method->invoke( $plugin, $posts[17], array( 'title', 'description' ) );
check( null === $card['suggestion'] && $meta[17]['_cmm_suggestion']['targets'] === array( 'description' ), 'Rescan migration cannot overwrite an in-flight Apply suggestion.' );
unset( $options['cmm_lock_17'] );
$files[17] = '/uploads/20191130_080935.jpg';
$posts[17] = image( '20191130_080935.jpg', '' );
$posts[17]->post_mime_type = 'image/jpeg';
$cached['baseline'] = array( 'title' => '20191130_080935.jpg', 'description' => '' );
$meta[17]['_cmm_suggestion'] = $cached;
$card = $item_method->invoke( $plugin, $posts[17], CMM_Plugin::missing( $posts[17], true ) );
check( array( 'title', 'description' ) === $card['missing'] && $card['suggestion']['title'] === $cached['title'] && array( 'title', 'description' ) === $meta[17]['_cmm_suggestion']['targets'], 'The reported filename title is recovered from a description-only cache during rescan.' );
echo "\n$checks behavior checks passed. No live API requests were made.\n";
