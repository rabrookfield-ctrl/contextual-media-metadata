<?php
defined( 'ABSPATH' ) || exit;

/** A bounded, rebuildable index of native WordPress image usage. */
class CMM_Index {
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'cmm_usage';
    }

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE $table (
            post_id bigint(20) unsigned NOT NULL,
            attachment_id bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (post_id,attachment_id),
            KEY attachment_id (attachment_id)
        ) $charset;" );
        update_option( 'cmm_schema', CMM_VERSION, false );
    }

    public static function types() {
        return array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
    }

    /** Only published, non-password-protected public content enters the index. */
    public static function eligible( $post ) {
        return $post && 'publish' === $post->post_status && '' === $post->post_password
            && in_array( $post->post_type, self::types(), true );
    }

    public static function refresh( $post_id ) {
        global $wpdb;
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
            return;
        }
        $table = self::table();
        if ( false === $wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) ) ) {
            return new WP_Error( 'cmm_index', 'Could not refresh the usage index.' );
        }
        $post = get_post( $post_id );
        if ( ! self::eligible( $post ) ) {
            return;
        }
        $ids = self::references( $post->post_content, $post_id );
        $ids[] = get_post_thumbnail_id( $post_id );
        /** Add image IDs from a page builder or custom metadata without rendering content. */
        $ids = apply_filters( 'cmm_usage_attachment_ids', $ids, $post );
        foreach ( array_unique( array_map( 'absint', (array) $ids ) ) as $id ) {
            if ( $id && wp_attachment_is_image( $id ) ) {
                if ( false === $wpdb->replace( $table, array( 'post_id' => $post_id, 'attachment_id' => $id ), array( '%d', '%d' ) ) ) {
                    return new WP_Error( 'cmm_index', 'Could not write the usage index.' );
                }
            }
        }
    }

    public static function references( $content, $post_id, $seen = array() ) {
        $ids = array();
        if ( count( $seen ) > 12 ) {
            return $ids;
        }
        self::blocks( parse_blocks( $content ), $post_id, $ids, $seen );
        // Classic images and Gutenberg HTML: require an actual img element.
        if ( preg_match_all( '/<img\b[^>]*>/is', $content, $images ) ) {
            foreach ( $images[0] as $image ) {
                if ( preg_match( '/\bwp-image-(\d+)\b/', $image, $match ) ) {
                    $ids[] = (int) $match[1];
                }
                if ( preg_match_all( '/\b(?:src|srcset|data-src|data-srcset)\s*=\s*(["\'])(.*?)\1/is', $image, $attrs ) ) {
                    foreach ( $attrs[2] as $value ) {
                        foreach ( explode( ',', html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) ) as $part ) {
                            $url = preg_split( '/\s+/', trim( $part ) )[0];
                            $id = self::url_id( $url );
                            if ( $id ) {
                                $ids[] = $id;
                            }
                        }
                    }
                }
            }
        }
        if ( preg_match_all( '/' . get_shortcode_regex( array( 'gallery' ) ) . '/s', $content, $galleries, PREG_SET_ORDER ) ) {
            foreach ( $galleries as $gallery ) {
                if ( '[' === $gallery[1] && ']' === $gallery[6] ) {
                    continue; // Escaped shortcode, not a displayed gallery.
                }
                $attrs = shortcode_parse_atts( $gallery[3] );
                $attrs = is_array( $attrs ) ? $attrs : array();
                $explicit = isset( $attrs['ids'] ) ? $attrs['ids'] : ( $attrs['include'] ?? '' );
                if ( $explicit ) {
                    $ids = array_merge( $ids, wp_parse_id_list( $explicit ) );
                } else {
                    $children = get_posts( array(
                        'post_type' => 'attachment', 'post_mime_type' => 'image', 'post_status' => 'inherit',
                        'post_parent' => isset( $attrs['id'] ) ? absint( $attrs['id'] ) : $post_id,
                        'exclude' => wp_parse_id_list( $attrs['exclude'] ?? '' ),
                        'numberposts' => -1, 'fields' => 'ids',
                    ) );
                    $ids = array_merge( $ids, $children );
                }
            }
        }
        return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
    }

    private static function blocks( $blocks, $post_id, &$ids, $seen ) {
        foreach ( $blocks as $block ) {
            $name = $block['blockName'] ?? '';
            $a = $block['attrs'] ?? array();
            if ( 'core/image' === $name && ! empty( $a['id'] ) ) {
                $ids[] = $a['id'];
            }
            if ( 'core/cover' === $name && 'video' !== ( $a['backgroundType'] ?? 'image' ) && ! empty( $a['id'] ) ) {
                $ids[] = $a['id'];
            }
            if ( 'core/media-text' === $name && 'image' === ( $a['mediaType'] ?? '' ) && ! empty( $a['mediaId'] ) ) {
                $ids[] = $a['mediaId'];
            }
            if ( 'core/gallery' === $name && ! empty( $a['ids'] ) ) {
                $ids = array_merge( $ids, (array) $a['ids'] );
            }
            if ( 'core/block' === $name && ! empty( $a['ref'] ) && ! in_array( (int) $a['ref'], $seen, true ) ) {
                $ref = get_post( (int) $a['ref'] );
                if ( $ref && 'wp_block' === $ref->post_type && 'publish' === $ref->post_status && '' === $ref->post_password ) {
                    $next = array_merge( $seen, array( (int) $a['ref'] ) );
                    $ids = array_merge( $ids, self::references( $ref->post_content, $post_id, $next ) );
                }
            }
            if ( ! empty( $block['innerBlocks'] ) ) {
                self::blocks( $block['innerBlocks'], $post_id, $ids, $seen );
            }
        }
    }

    private static function url_id( $url ) {
        static $cache = array();
        $url = preg_replace( '/[?#].*$/', '', $url );
        if ( 0 === strpos( $url, '//' ) ) {
            $url = ( is_ssl() ? 'https:' : 'http:' ) . $url;
        } elseif ( 0 === strpos( $url, '/' ) ) {
            $url = home_url( $url );
        }
        if ( isset( $cache[ $url ] ) ) {
            return $cache[ $url ];
        }
        // Do not fetch URLs. This function only looks up local attachment records.
        $id = attachment_url_to_postid( $url );
        if ( ! $id ) {
            $normalized = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $url );
            $id = attachment_url_to_postid( $normalized );
        }
        $cache[ $url ] = (int) $id;
        return (int) $id;
    }

    public static function usage( $id ) {
        global $wpdb;
        $table = self::table();
        $post_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT u.post_id FROM $table u INNER JOIN {$wpdb->posts} p ON p.ID=u.post_id
            WHERE u.attachment_id=%d AND p.post_status='publish' AND p.post_password=''
            ORDER BY p.post_date DESC, p.ID DESC", $id
        ) );
        $posts = array();
        foreach ( $post_ids as $post_id ) {
            $post = get_post( $post_id );
            if ( self::eligible( $post ) && current_user_can( 'read_post', $post_id ) ) {
                $posts[] = $post;
            }
        }
        return $posts;
    }

    public static function plain( $text ) {
        // Strip scripts/styles before stripping remaining HTML. Never execute content.
        $text = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $text );
        $text = strip_shortcodes( $text );
        $text = wp_strip_all_tags( $text, true );
        $text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
        return trim( preg_replace( '/\s+/u', ' ', $text ) );
    }

    public static function contexts( $posts, $id ) {
        $contexts = array();
        foreach ( array_slice( $posts, 0, 12 ) as $post ) {
            $text = self::plain( $post->post_content );
            // Include an introduction plus text near the first explicit image reference.
            $near = '';
            $needle = 'wp-image-' . $id;
            $at = strpos( $post->post_content, $needle );
            if ( false === $at ) {
                $at = strpos( $post->post_content, '"id":' . $id );
            }
            if ( false !== $at ) {
                $near = self::plain( substr( $post->post_content, max( 0, $at - 1400 ), 3200 ) );
            }
            $contexts[] = array(
                'post_title' => self::plain( $post->post_title ),
                'introduction' => mb_substr( $text, 0, 1800 ),
                'near_image' => mb_substr( $near, 0, 1800 ),
            );
        }
        return $contexts;
    }
}
