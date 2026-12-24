<?php
defined( 'ABSPATH' ) || exit;

class CMM_Plugin {
    public function __construct() {
        add_action( 'admin_menu', array( $this, 'menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
        add_action( 'admin_init', array( $this, 'settings' ) );
        add_action( 'admin_post_cmm_save_api_key', array( $this, 'save_api_key' ) );
        add_action( 'rest_api_init', array( $this, 'routes' ) );
        add_action( 'save_post', array( $this, 'refresh' ), 20 );
        add_action( 'updated_post_meta', array( $this, 'thumbnail' ), 10, 4 );
        add_action( 'added_post_meta', array( $this, 'thumbnail' ), 10, 4 );
        add_action( 'deleted_post_meta', array( $this, 'thumbnail' ), 10, 4 );
        add_action( 'before_delete_post', array( $this, 'remove_usage' ) );
    }

    public function settings() {
        register_setting( 'cmm_settings', 'cmm_model', array( 'sanitize_callback' => function ( $value ) {
            return preg_match( '/^[a-zA-Z0-9._:-]{1,100}$/', (string) $value ) ? $value : 'gpt-4.1-mini';
        } ) );
        register_setting( 'cmm_settings', 'cmm_language', array( 'sanitize_callback' => function ( $value ) {
            return mb_substr( sanitize_text_field( $value ), 0, 100 );
        } ) );
        if ( get_option( 'cmm_schema' ) !== CMM_VERSION ) {
            CMM_Index::install();
        }
    }

    public function menu() {
        add_media_page( 'Contextual Media Metadata', 'AI Metadata', 'manage_options', 'cmm', array( $this, 'page' ) );
    }

    public function save_api_key() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'You cannot change the API key.', '', array( 'response' => 403 ) );
        }
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_die( 'Use the settings form to change the API key.', '', array( 'response' => 405 ) );
        }
        check_admin_referer( 'cmm_save_api_key' );
        $result = $this->store_api_key(
            isset( $_POST['cmm_api_key'] ) ? wp_unslash( $_POST['cmm_api_key'] ) : '',
            isset( $_POST['cmm_key_action'] ) && 'remove' === $_POST['cmm_key_action']
        );
        $status = is_wp_error( $result ) ? ( 'cmm_key_save' === $result->get_error_code() ? 'failed' : 'invalid' ) : $result;
        wp_safe_redirect( add_query_arg( 'cmm_key_status', $status, admin_url( 'upload.php?page=cmm' ) ) );
        exit;
    }

    // Only called by the capability- and nonce-checked admin handler above.
    public function store_api_key( $value, $remove = false ) {
        if ( $remove ) {
            delete_option( 'cmm_openai_api_key' );
            return 'removed';
        }
        if ( ! is_string( $value ) ) {
            return new WP_Error( 'cmm_key_format', 'Paste a valid OpenAI API key.' );
        }
        $value = trim( $value );
        if ( '' === $value ) {
            return 'unchanged';
        }
        if ( ! preg_match( '/^sk-[A-Za-z0-9_-]{16,509}$/D', $value ) ) {
            return new WP_Error( 'cmm_key_format', 'Paste a valid OpenAI API key.' );
        }
        if ( '' !== CMM_AI::server_key() ) {
            return 'server';
        }
        update_option( 'cmm_openai_api_key', $value, false );
        return get_option( 'cmm_openai_api_key', '' ) === $value ? 'saved' : new WP_Error( 'cmm_key_save', 'Could not save the API key.' );
    }

    public function assets( $hook ) {
        if ( 'media_page_cmm' !== $hook ) {
            return;
        }
        wp_enqueue_style( 'cmm', plugins_url( 'assets/admin.css', CMM_FILE ), array(), CMM_VERSION );
        wp_enqueue_script( 'cmm', plugins_url( 'assets/admin.js', CMM_FILE ), array(), CMM_VERSION, true );
        wp_localize_script( 'cmm', 'CMM', array(
            'root' => esc_url_raw( rest_url( 'cmm/v1/' ) ),
            'nonce' => wp_create_nonce( 'wp_rest' ),
        ) );
    }

    public function page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        ?>
        <div class="wrap cmm-wrap">
            <h1>Contextual Media Metadata</h1>
            <p>Fill missing image titles and descriptions using the image and the published posts that use it. Review and edit suggestions before applying them.</p>
            <p><strong>Captions and alt text are never changed.</strong> Image files, filenames, post bodies, and attachment slugs are not modified.</p>
            <?php
            $key_status = isset( $_GET['cmm_key_status'] ) && is_string( $_GET['cmm_key_status'] ) ? $_GET['cmm_key_status'] : '';
            $key_notices = array(
                'saved' => 'API key saved. You can now generate suggestions.',
                'removed' => 'Saved API key removed. Any server-configured key remains active.',
                'unchanged' => 'API key unchanged. Paste a key to add or replace it.',
                'server' => 'A server-configured API key takes priority. No replacement was saved.',
                'invalid' => 'API key was not saved. Paste a valid OpenAI API key starting with sk- and try again.',
                'failed' => 'The API key could not be saved. Check database access and try again.',
            );
            if ( isset( $key_notices[ $key_status ] ) ) {
                echo '<div class="notice notice-' . ( in_array( $key_status, array( 'invalid', 'failed' ), true ) ? 'error' : 'success' ) . '"><p>' . esc_html( $key_notices[ $key_status ] ) . '</p></div>';
            }
            ?>
            <details class="cmm-settings" <?php echo $key_status ? 'open' : ''; ?>><summary>API and language settings</summary>
                <p>API key: <strong><?php echo CMM_AI::server_key() ? 'Configured on the server' : ( CMM_AI::key() ? 'Saved in settings' : 'Not configured' ); ?></strong></p>
                <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" autocomplete="off">
                    <input type="hidden" name="action" value="cmm_save_api_key">
                    <?php wp_nonce_field( 'cmm_save_api_key' ); ?>
                    <p><label for="cmm-api-key">OpenAI API key</label><br>
                    <input type="password" id="cmm-api-key" name="cmm_api_key" value="" class="regular-text" maxlength="512" autocomplete="new-password" spellcheck="false" autocapitalize="none" aria-describedby="cmm-key-help" <?php disabled( '' !== CMM_AI::server_key() ); ?>></p>
                    <p id="cmm-key-help">Paste your key to add or replace it. Leave blank to keep the current key. The saved key is never displayed. Saving does not make an OpenAI request.</p>
                    <p>The key is stored in this site's WordPress database and may be included in backups. A key configured in <code>wp-config.php</code> or the server environment takes priority.</p>
                    <p><button type="submit" name="cmm_key_action" value="save" class="button button-secondary" <?php disabled( '' !== CMM_AI::server_key() ); ?>>Save API key</button>
                    <?php if ( get_option( 'cmm_openai_api_key', '' ) ) : ?>
                        <button type="submit" name="cmm_key_action" value="remove" class="button">Remove saved API key</button>
                    <?php endif; ?></p>
                </form>
                <form action="options.php" method="post">
                    <?php settings_fields( 'cmm_settings' ); ?>
                    <p><label>OpenAI model <input name="cmm_model" value="<?php echo esc_attr( get_option( 'cmm_model', 'gpt-4.1-mini' ) ); ?>" required pattern="[a-zA-Z0-9._:\-]{1,100}"></label></p>
                    <p>Choose a model available to your API project that supports image input, the Responses API, and Structured Outputs.</p>
                    <p><label>Metadata language <input name="cmm_language" maxlength="100" value="<?php echo esc_attr( get_option( 'cmm_language', 'English' ) ); ?>" required></label></p>
                    <?php submit_button( 'Save settings', 'secondary' ); ?>
                </form>
            </details>
            <div class="cmm-controls">
                <label><input type="checkbox" id="cmm-filenames"> Also treat filename-style and camera-generated titles as missing</label>
                <p>Blank titles and titles exactly matching “Placeholder Image” count as missing. This checkbox also includes filename-style titles (including upload/edit suffixes), “Camera FV-5”, and “Image” followed by a long numeric ID. It cannot prove whether you entered one of these titles yourself. Other existing titles and descriptions are preserved.</p>
                <button class="button button-primary" id="cmm-scan">Scan media library</button>
                <button class="button" id="cmm-stop" disabled>Stop</button>
                <p id="cmm-progress" role="status" aria-live="polite">Ready to scan. Scanning does not call OpenAI.</p>
            </div>
            <p class="cmm-disclosure">Generating sends a local image copy, existing title/description, and excerpts from up to 12 matching published posts to OpenAI. API usage is billed to your OpenAI account. Private, draft, and password-protected posts are excluded. Unused images can be described from the image alone.</p>
            <p>Usage detection covers native image/gallery/cover/media-text blocks, synced blocks, classic images/galleries, and featured images. Page builders, theme-injected images, and CDN-only references may need an adapter. Rescan after changing synced blocks or image usage.</p>
            <p><button type="button" class="button" id="cmm-select-all" disabled>Select all</button>
                <button type="button" class="button" id="cmm-clear-selection" disabled>Clear selection</button>
                <button type="button" class="button button-primary" id="cmm-generate" disabled>Generate selected suggestions</button>
                <button type="button" class="button" id="cmm-apply-all" disabled>Apply all suggestions (0)</button>
                <span id="cmm-count" role="status" aria-live="polite"></span></p>
            <p>Select all selects every supported image in the scan results. Selecting images does not generate or apply metadata.</p>
            <p>Apply all suggestions saves every ready suggestion in these results, including your edits. Review them first. It makes no OpenAI requests; Stop pauses after the current image, and Undo is retained for each applied image.</p>
            <div id="cmm-results"></div>
            <h2>Recent applied changes</h2>
            <p>Undo is available for the most recent change to each image, provided its generated fields have not been edited since. The latest 50 images are shown first; load more to reach older changes.</p>
            <div id="cmm-history"></div>
            <button type="button" class="button" id="cmm-history-more" hidden>Load more changes</button>
        </div>
        <?php
    }

    public function refresh( $post_id ) {
        if ( get_option( 'cmm_schema' ) === CMM_VERSION ) {
            CMM_Index::refresh( $post_id );
        }
    }

    public function thumbnail( $meta_id, $post_id, $key, $value ) {
        if ( '_thumbnail_id' === $key ) {
            $this->refresh( $post_id );
        }
    }

    public function remove_usage( $post_id ) {
        global $wpdb;
        $wpdb->delete( CMM_Index::table(), array( 'post_id' => $post_id ), array( '%d' ) );
        $wpdb->delete( CMM_Index::table(), array( 'attachment_id' => $post_id ), array( '%d' ) );
    }

    public function routes() {
        foreach ( array( 'scan/start' => 'start', 'scan/step' => 'step', 'generate' => 'generate', 'apply' => 'apply', 'undo' => 'undo', 'history' => 'history' ) as $route => $method ) {
            register_rest_route( 'cmm/v1', '/' . $route, array(
                'methods' => 'POST', 'callback' => array( $this, $method ),
                'permission_callback' => function () {
                    return current_user_can( 'manage_options' ) && current_user_can( 'upload_files' );
                },
            ) );
        }
    }

    private function scan_key() {
        return 'cmm_scan_' . get_current_user_id();
    }

    public function history( $request = null ) {
        $exclude = $request ? $request->get_param( 'exclude' ) : array();
        $exclude = is_array( $exclude ) ? array_map( 'absint', array_slice( $exclude, 0, 10000 ) ) : array();
        $posts = get_posts( array(
            'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image',
            'meta_key' => '_cmm_last_change', 'posts_per_page' => 50,
            'orderby' => 'modified', 'order' => 'DESC',
            'post__not_in' => $exclude,
        ) );
        $items = array();
        foreach ( $posts as $post ) {
            if ( current_user_can( 'edit_post', $post->ID ) ) {
                $items[] = array( 'id' => $post->ID, 'title' => $post->post_title, 'edit' => get_edit_post_link( $post->ID, 'raw' ) );
            }
        }
        return $items;
    }

    public function start( $request ) {
        global $wpdb;
        $state = array(
            'token' => wp_generate_uuid4(), 'phase' => 'posts', 'cursor' => 0,
            'maximum' => (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ),
            'filenames' => rest_sanitize_boolean( $request->get_param( 'filenames' ) ),
            'posts' => 0, 'images' => 0, 'found' => 0,
        );
        set_transient( $this->scan_key(), $state, DAY_IN_SECONDS );
        return $state;
    }

    public function step( $request ) {
        global $wpdb;
        $state = get_transient( $this->scan_key() );
        if ( ! $state || ! hash_equals( $state['token'], (string) $request->get_param( 'token' ) ) ) {
            return new WP_Error( 'cmm_scan', 'This scan expired or was replaced. Start a new scan.', array( 'status' => 409 ) );
        }
        $items = array();
        if ( 'posts' === $state['phase'] ) {
            $types = CMM_Index::types();
            $placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
            $args = array_merge( array( $state['cursor'], $state['maximum'] ), $types );
            $ids = $types ? $wpdb->get_col( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE ID>%d AND ID<=%d AND post_status='publish'
                AND post_password='' AND post_type IN ($placeholders) ORDER BY ID ASC LIMIT 20", $args
            ) ) : array();
            foreach ( $ids as $id ) {
                $result = CMM_Index::refresh( $id );
                if ( is_wp_error( $result ) ) {
                    return $result;
                }
                $state['cursor'] = (int) $id;
                $state['posts']++;
            }
            if ( count( $ids ) < 20 ) {
                $state['phase'] = 'images';
                $state['cursor'] = 0;
            }
        } elseif ( 'images' === $state['phase'] ) {
            $ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE ID>%d AND ID<=%d AND post_type='attachment'
                AND post_status='inherit' AND post_mime_type LIKE 'image/%%' ORDER BY ID ASC LIMIT 50",
                $state['cursor'], $state['maximum']
            ) );
            foreach ( $ids as $id ) {
                $post = get_post( $id );
                $state['cursor'] = (int) $id;
                $state['images']++;
                $missing = self::missing( $post, $state['filenames'] );
                if ( $missing && current_user_can( 'edit_post', $id ) ) {
                    $items[] = $this->item( $post, $missing );
                    $state['found']++;
                }
            }
            if ( count( $ids ) < 50 ) {
                $state['phase'] = 'done';
            }
        }
        if ( $wpdb->last_error ) {
            return new WP_Error( 'cmm_database', 'A database error interrupted the scan. Check your WordPress database and restart.' );
        }
        set_transient( $this->scan_key(), $state, DAY_IN_SECONDS );
        return array( 'state' => $state, 'items' => $items );
    }

    public static function missing( $post, $filenames ) {
        $fields = array();
        $title = trim( $post->post_title );
        $filename_title = $filenames && self::generated_title( $title );
        if ( $filenames && '' !== $title ) {
            $file = get_attached_file( $post->ID );
            $names = array( basename( (string) $file ) );
            if ( function_exists( 'wp_get_original_image_path' ) ) {
                $names[] = basename( (string) wp_get_original_image_path( $post->ID ) );
            }
            $normalized = self::normalize_filename( $title );
            foreach ( $names as $name ) {
                if ( '' !== $name && in_array( $normalized, self::filename_variants( $name ), true ) ) {
                    $filename_title = true;
                }
            }
        }
        if ( '' === $title || self::placeholder_title( $title ) || $filename_title ) {
            $fields[] = 'title';
        }
        if ( '' === trim( CMM_Index::plain( $post->post_content ) ) ) {
            $fields[] = 'description';
        }
        return $fields;
    }

    private static function normalize_filename( $value ) {
        // Titles imported from media can retain the image extension.
        $value = preg_replace( '/\.(?:jpe?g|png|webp|gif|avif|heic|heif|tiff?|bmp)$/i', '', trim( $value ) );
        $value = preg_replace( '/(?:-(?:scaled|rotated))+$/i', '', $value );
        return strtolower( trim( preg_replace( '/[\s_-]+/u', ' ', $value ) ) );
    }

    /** WordPress may append collision, edit, rotation, or size suffixes after importing a title. */
    private static function filename_variants( $name ) {
        $stem = preg_replace( '/\.(?:jpe?g|png|webp|gif|avif|heic|heif|tiff?|bmp)$/i', '', $name );
        $variants = array( self::normalize_filename( $name ) );
        do {
            $before = $stem;
            $stem = preg_replace( '/-(?:scaled|rotated|edited|e[0-9]{13}|[0-9]+x[0-9]+|[1-9][0-9]{0,3})$/i', '', $stem );
            if ( $stem !== $before && '' !== $stem ) {
                $variants[] = self::normalize_filename( $stem );
            }
        } while ( $stem !== $before );
        return array_unique( $variants );
    }

    /** Narrow known import placeholders; arbitrary EXIF titles can be meaningful. */
    private static function generated_title( $title ) {
        return (bool) preg_match( '/^(?:Camera\s+FV-5|Image[ _-]+[0-9]{10,}(?:-[0-9]+)?)$/i', trim( $title ) );
    }

    private static function placeholder_title( $title ) {
        return 'placeholder image' === strtolower( trim( preg_replace( '/\s+/u', ' ', $title ) ) );
    }

    /** AI results always include both fields; reuse paid results when only scan targets changed. */
    public static function reuse_suggestion( $cached, $post, $targets, $source_hash ) {
        if ( ! is_array( $cached ) || ( $cached['baseline'] ?? null ) !== self::baseline( $post )
            || ( $cached['source_hash'] ?? '' ) !== $source_hash ) {
            return null;
        }
        foreach ( $targets as $field ) {
            if ( ! in_array( $field, array( 'title', 'description' ), true ) || ! isset( $cached[ $field ] )
                || ! is_string( $cached[ $field ] ) || '' === trim( $cached[ $field ] ) ) {
                return null;
            }
        }
        $cached['targets'] = $targets;
        return $cached;
    }

    private function item( $post, $missing ) {
        $usages = CMM_Index::usage( $post->ID );
        $links = array();
        foreach ( $usages as $usage ) {
            $links[] = array( 'title' => CMM_Index::plain( $usage->post_title ), 'url' => get_permalink( $usage ) );
        }
        $suggestion = get_post_meta( $post->ID, '_cmm_suggestion', true );
        $reused = self::reuse_suggestion( $suggestion, $post, $missing, self::source_hash( $usages ) );
        if ( $reused && $reused !== $suggestion ) {
            // The lock prevents a scan from replacing a suggestion while Apply consumes it.
            $reused = $this->locked( $post->ID, function () use ( $post, $missing, $usages ) {
                $current = get_post( $post->ID );
                if ( ! $current || self::baseline( $current ) !== self::baseline( $post ) ) {
                    return null;
                }
                $cached = get_post_meta( $post->ID, '_cmm_suggestion', true );
                $updated = self::reuse_suggestion( $cached, $current, $missing, self::source_hash( $usages ) );
                if ( $updated && $updated !== $cached && ! update_post_meta( $post->ID, '_cmm_suggestion', wp_slash( $updated ) ) ) {
                    return null;
                }
                return $updated;
            } );
        }
        $suggestion = is_wp_error( $reused ) ? null : $reused;
        return array(
            'id' => $post->ID, 'title' => $post->post_title, 'description' => $post->post_content,
            'missing' => $missing, 'image' => wp_get_attachment_image_url( $post->ID, 'medium' ),
            'edit' => get_edit_post_link( $post->ID, 'raw' ), 'usages' => $links,
            'supported' => in_array( $post->post_mime_type, array( 'image/jpeg', 'image/png', 'image/webp' ), true ),
            'suggestion' => $suggestion,
            'can_undo' => (bool) get_post_meta( $post->ID, '_cmm_last_change', true ),
        );
    }

    private static function baseline( $post ) {
        return array( 'title' => $post->post_title, 'description' => $post->post_content );
    }

    private static function source_hash( $posts ) {
        $source = array( get_option( 'cmm_model', 'gpt-4.1-mini' ), get_option( 'cmm_language', 'English' ) );
        foreach ( $posts as $post ) {
            $source[] = array( $post->ID, $post->post_title, $post->post_content );
        }
        return hash( 'sha256', wp_json_encode( $source ) );
    }

    private function attachment( $request ) {
        $post = get_post( absint( $request->get_param( 'id' ) ) );
        if ( ! $post || 'attachment' !== $post->post_type || ! wp_attachment_is_image( $post->ID ) || 'trash' === $post->post_status ) {
            return new WP_Error( 'cmm_image', 'Image not found.', array( 'status' => 404 ) );
        }
        if ( ! current_user_can( 'edit_post', $post->ID ) ) {
            return new WP_Error( 'cmm_permission', 'You cannot edit this image.', array( 'status' => 403 ) );
        }
        return $post;
    }

    /** Prevent two plugin operations on the same attachment from overlapping. */
    private function locked( $id, $callback ) {
        $key = 'cmm_lock_' . $id;
        $now = time();
        $old = get_option( $key );
        if ( $old && (int) $old < $now - 180 ) {
            // Compare before removing an expired lock; never remove a newly renewed one.
            global $wpdb;
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s", $key, (string) $old ) );
            wp_cache_delete( $key, 'options' );
        }
        if ( ! add_option( $key, (string) $now, '', false ) ) {
            return new WP_Error( 'cmm_busy', 'This image is already being processed. Try again shortly.', array( 'status' => 409 ) );
        }
        try {
            return $callback();
        } finally {
            delete_option( $key );
        }
    }

    public function generate( $request ) {
        $post = $this->attachment( $request );
        if ( is_wp_error( $post ) ) {
            return $post;
        }
        $state = get_transient( $this->scan_key() );
        if ( ! $state || 'done' !== $state['phase'] || ! hash_equals( $state['token'], (string) $request->get_param( 'token' ) ) ) {
            return new WP_Error( 'cmm_scan', 'Complete a fresh scan before generating suggestions.', array( 'status' => 409 ) );
        }
        $targets = self::missing( $post, $state['filenames'] );
        if ( ! $targets ) {
            return new WP_Error( 'cmm_complete', 'This image already has a title and description.' );
        }
        return $this->locked( $post->ID, function () use ( $post, $targets ) {
            $posts = CMM_Index::usage( $post->ID );
            $source_hash = self::source_hash( $posts );
            $cached = get_post_meta( $post->ID, '_cmm_suggestion', true );
            $reused = self::reuse_suggestion( $cached, $post, $targets, $source_hash );
            if ( $reused ) {
                if ( $reused !== $cached && ! update_post_meta( $post->ID, '_cmm_suggestion', wp_slash( $reused ) ) ) {
                    return new WP_Error( 'cmm_save', 'Could not prepare the saved suggestion for these fields.' );
                }
                return $reused;
            }
            $result = CMM_AI::generate( $post, CMM_Index::contexts( $posts, $post->ID ) );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            $result['baseline'] = self::baseline( $post );
            $result['targets'] = $targets;
            $result['generated_at'] = gmdate( 'c' );
            $result['usage_count'] = count( $posts );
            $result['context_count'] = min( 12, count( $posts ) );
            $result['model'] = get_option( 'cmm_model', 'gpt-4.1-mini' );
            $result['source_hash'] = $source_hash;
            if ( ! update_post_meta( $post->ID, '_cmm_suggestion', wp_slash( $result ) ) ) {
                return new WP_Error( 'cmm_save', 'The API returned metadata, but WordPress could not save the suggestion.' );
            }
            return $result;
        } );
    }

    public function apply( $request ) {
        $post = $this->attachment( $request );
        if ( is_wp_error( $post ) ) {
            return $post;
        }
        return $this->locked( $post->ID, function () use ( $request, $post ) {
            clean_post_cache( $post->ID );
            $post = get_post( $post->ID );
            $suggestion = get_post_meta( $post->ID, '_cmm_suggestion', true );
            if ( ! is_array( $suggestion ) || ( $suggestion['baseline'] ?? null ) !== self::baseline( $post ) ) {
                return new WP_Error( 'cmm_conflict', 'Metadata changed since this suggestion was generated. Rescan before applying.', array( 'status' => 409 ) );
            }
            $map = array( 'title' => 'post_title', 'description' => 'post_content' );
            $update = array( 'ID' => $post->ID );
            $before = array();
            $after = array();
            foreach ( $suggestion['targets'] as $field ) {
                if ( ! isset( $map[ $field ] ) ) {
                    continue;
                }
                $value = $request->get_param( $field );
                if ( ! is_string( $value ) ) {
                    return new WP_Error( 'cmm_value', 'Provide text for each missing field.' );
                }
                $value = 'title' === $field ? sanitize_text_field( $value ) : sanitize_textarea_field( $value );
                if ( '' === trim( $value ) || mb_strlen( $value ) > ( 'title' === $field ? 160 : 1500 ) ) {
                    return new WP_Error( 'cmm_value', 'Titles must contain 1–160 characters; descriptions must contain 1–1500.' );
                }
                $before[ $field ] = $post->{$map[ $field ]};
                $after[ $field ] = $value;
                $update[ $map[ $field ] ] = $value;
            }
            // Save the undo record before changing the attachment. It remains harmless
            // if an update fails because undo checks that the applied values match.
            $history = array( 'before' => $before, 'after' => $after, 'at' => gmdate( 'c' ), 'user' => get_current_user_id() );
            if ( ! update_post_meta( $post->ID, '_cmm_last_change', wp_slash( $history ) ) ) {
                return new WP_Error( 'cmm_backup', 'Could not save an undo record; nothing was changed.' );
            }
            $result = wp_update_post( wp_slash( $update ), true );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            delete_post_meta( $post->ID, '_cmm_suggestion' );
            return array( 'ok' => true, 'message' => 'Metadata applied. Captions and alt text were unchanged.' );
        } );
    }

    public function undo( $request ) {
        $post = $this->attachment( $request );
        if ( is_wp_error( $post ) ) {
            return $post;
        }
        return $this->locked( $post->ID, function () use ( $post ) {
            clean_post_cache( $post->ID );
            $post = get_post( $post->ID );
            $history = get_post_meta( $post->ID, '_cmm_last_change', true );
            if ( ! is_array( $history ) || empty( $history['after'] ) ) {
                return new WP_Error( 'cmm_undo', 'There is no saved change to undo.' );
            }
            $map = array( 'title' => 'post_title', 'description' => 'post_content' );
            $update = array( 'ID' => $post->ID );
            foreach ( $history['after'] as $field => $value ) {
                if ( ! isset( $map[ $field ] ) || $post->{$map[ $field ]} !== $value ) {
                    return new WP_Error( 'cmm_conflict', 'A generated field has been edited since it was applied. Undo was stopped to preserve those edits.', array( 'status' => 409 ) );
                }
                $update[ $map[ $field ] ] = $history['before'][ $field ];
            }
            $result = wp_update_post( wp_slash( $update ), true );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            delete_post_meta( $post->ID, '_cmm_last_change' );
            delete_post_meta( $post->ID, '_cmm_suggestion' );
            return array( 'ok' => true, 'message' => 'Previous metadata restored. Rescan to generate again.' );
        } );
    }
}
