<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once VELOCIPIX_PLUGIN_PATH . 'admin/class-velocipix-admin.php';
require_once VELOCIPIX_PLUGIN_PATH . 'includes/class-velocipix-image-optimizer.php';
require_once VELOCIPIX_PLUGIN_PATH . 'admin/class-velocipix-media-library.php';
require_once VELOCIPIX_PLUGIN_PATH . 'includes/class-velocipix-bulk-optimizer.php';
require_once VELOCIPIX_PLUGIN_PATH . 'includes/class-velocipix-elementor-analyzer.php';
require_once VELOCIPIX_PLUGIN_PATH . 'includes/class-velocipix-delivery-engine.php';
require_once VELOCIPIX_PLUGIN_PATH . 'includes/class-velocipix-elementor-integration.php';
require_once VELOCIPIX_PLUGIN_PATH . 'includes/class-velocipix-frontend-storage.php';

class VelociPix_Plugin {

    const MAX_FRONTEND_ANALYSIS_URL_LENGTH = 2048;
    const MAX_FRONTEND_ANALYSIS_DIMENSION = 32768;
    const MAX_FRONTEND_ANALYSIS_RATIO = 100;
    const FRONTEND_ANALYSIS_RESOLUTION_TTL = 600;

    protected $loader;
    protected $admin;
    protected $optimizer;
    protected $media_library;
    protected $bulk_optimizer;
    protected $delivery_engine;
    private $elementor_integration;
    private $analyzer;
    private $frontend_storage;
    private $post_attachment_cache = [];

    public function __construct() {

        $this->loader = new VelociPix_Loader();
        $this->optimizer = new VelociPix_Image_Optimizer();
        $this->frontend_storage = new VelociPix_Frontend_Storage();
        $this->media_library = new VelociPix_Media_Library(
            $this->frontend_storage
        );
        $this->bulk_optimizer = new VelociPix_Bulk_Optimizer();
        $this->delivery_engine = new VelociPix_Delivery_Engine();
        $this->analyzer = new VelociPix_Elementor_Analyzer(
            $this->frontend_storage
        );
        $this->admin = new VelociPix_Admin( $this->analyzer );
        $this->elementor_integration = new VelociPix_Elementor_Integration(
            $this->optimizer
        );

        $this->define_admin_hooks();

        add_action(
            'wp_enqueue_scripts',
            [ $this, 'enqueue_frontend_assets' ]
        );
        add_action(
            'wp_ajax_velocipix_frontend_analysis',
            [ $this, 'receive_frontend_analysis' ]
        );

    }

    private function define_admin_hooks() {

        $this->loader->add_action(
            'admin_enqueue_scripts',
            $this->admin,
            'enqueue_assets'
        );
    }

    public function run() {
        $this->loader->run();
    }

    public function enqueue_frontend_assets() {

        $post_id = get_the_ID();

        if (
            ! is_user_logged_in()
            || ! $post_id
            || ! current_user_can( 'edit_post', $post_id )
            || ! $this->is_frontend_analysis_enabled()
            || ! is_singular()
        ) {
            return;
        }

        $upload_dir = wp_upload_dir();
        $background_attachments = [];

        if ( $this->is_elementor_available() ) {
            $background_attachments =
                $this->analyzer->get_background_attachment_map(
                    get_the_ID()
                );
        }

        wp_enqueue_script(
            'velocipix-frontend-analyzer',
            VELOCIPIX_PLUGIN_URL . 'assets/js/velocipix-frontend-analyzer.js',
            [],
            VELOCIPIX_VERSION,
            true
        );

        wp_localize_script(
            'velocipix-frontend-analyzer',
            'velocipixFrontend',
            [
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce' => wp_create_nonce( 'velocipix_frontend_analysis' ),
                'post_id' => $post_id,
                'uploadsBaseUrls' => $this->get_upload_base_urls(
                    $upload_dir['baseurl']
                ),
                'attachmentHosts' => $this->get_background_attachment_hosts(
                    $background_attachments
                ),
                'backgroundAttachments' =>
                    $background_attachments,
                'debug' => current_user_can( 'manage_options' )
                    && ! empty(
                        get_option( 'velocipix_settings', [] )['enable_debug_mode']
                    ),
            ]
        );
    }


    public function receive_frontend_analysis() {

        if ( ! is_user_logged_in() ) {
            wp_send_json_error(
                [ 'message' => 'You must be logged in to submit frontend analysis.' ],
                403
            );
        }

        $post_id = absint( $_POST['post_id'] ?? 0 );

        if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error(
                [ 'message' => 'You are not allowed to analyze this page.' ],
                403
            );
        }

        check_ajax_referer( 'velocipix_frontend_analysis', 'nonce' );

        if ( ! $this->is_frontend_analysis_enabled() ) {
            wp_send_json_error(
                [ 'message' => 'Frontend analysis is disabled.' ],
                403
            );
        }

        $items = $this->get_frontend_analysis_items();


        $post = get_post( $post_id );

        if (
            ! $post_id
            || ! $post
            || ! is_post_publicly_viewable( $post )
            || ! is_array( $items )
            || count( $items ) > 20
        ) {
            wp_send_json_error(
                [ 'message' => 'Invalid frontend analysis batch.' ],
                400
            );
        }

        $records = [];
        $resolution_cache = [];
        $rejected = 0;

        foreach ( $items as $item ) {
            $record = $this->validate_frontend_analysis_item(
                $item,
                $post_id,
                $resolution_cache
            );

            if ( empty( $record ) ) {
                $rejected++;
                continue;
            }

            $records[] = $record;
        }

        $unique_records = [];

        foreach ( $records as $record ) {
            $key = $record['post_id'] . ':' .
                $record['attachment_id'];

            if (
                empty( $unique_records[ $key ] )
                || $record['ratio'] > $unique_records[ $key ]['ratio']
            ) {
                $unique_records[ $key ] = $record;
            }
        }

        $records = array_values( $unique_records );

        if ( $records ) {
            $saved = $this->frontend_storage->save_frontend_analysis(
                $records
            );

            if ( false === $saved ) {
                wp_send_json_error(
                    [ 'message' => 'Unable to save frontend analysis.' ],
                    500
                );
            }
        }

        wp_send_json_success(
            [
                'accepted' => count( $records ),
                'rejected' => $rejected,
            ]
        );
    }

    private function is_frontend_analysis_enabled() {

        $settings = get_option( 'velocipix_settings', [] );

        return ! empty( $settings['enable_frontend_analysis'] );
    }

    private function get_frontend_analysis_items() {

        $items = wp_unslash( $_POST['items'] ?? [] );

        if ( is_string( $items ) ) {
            $items = json_decode( $items, true );
        }

        return $items;
    }

    private function validate_frontend_analysis_item(
        $item,
        $post_id,
        array &$resolution_cache
    ) {

        if ( ! is_array( $item ) ) {
            return [];
        }

        if (
            ! isset( $item['image_url'] )
            || ! is_string( $item['image_url'] )
            || ( isset( $item['page_url'] )
                && ! is_string( $item['page_url'] ) )
            || ( isset( $item['rendered_width'] )
                && ! is_scalar( $item['rendered_width'] ) )
            || ( isset( $item['natural_width'] )
                && ! is_scalar( $item['natural_width'] ) )
            || ( isset( $item['attachment_id'] )
                && ! is_scalar( $item['attachment_id'] ) )
        ) {
            return [];
        }

        $rendered_width = absint( $item['rendered_width'] ?? 0 );
        $natural_width = absint( $item['natural_width'] ?? 0 );
        $attachment_id = absint( $item['attachment_id'] ?? 0 );
        $image_url = esc_url_raw( $item['image_url'] ?? '' );

        if (
            strlen( $image_url ) > self::MAX_FRONTEND_ANALYSIS_URL_LENGTH
            || strlen( $item['page_url'] ?? '' )
                > self::MAX_FRONTEND_ANALYSIS_URL_LENGTH
        ) {
            return [];
        }

        if (
            ! $rendered_width
            || ! $natural_width
            || $rendered_width > self::MAX_FRONTEND_ANALYSIS_DIMENSION
            || $natural_width > self::MAX_FRONTEND_ANALYSIS_DIMENSION
        ) {
            return [];
        }

        if (
            $attachment_id
            && ! $this->is_valid_image_attachment( $attachment_id )
        ) {
            return [];
        }

        if (
            ! $this->is_valid_image_url(
                $image_url,
                $attachment_id
            )
        ) {
            return [];
        }

        if ( ! $attachment_id ) {
            if ( isset( $resolution_cache[ $image_url ] ) ) {
                $attachment_id = $resolution_cache[ $image_url ];
            } else {
                $attachment_id = $this->resolve_attachment_url( $image_url );
                $resolution_cache[ $image_url ] = $attachment_id;
            }
        }

        if ( ! $this->is_valid_image_attachment( $attachment_id ) ) {
            return [];
        }

        if (
            ! $this->is_attachment_allowed_for_post(
                $post_id,
                $attachment_id
            )
            || ! $this->is_url_for_attachment(
                $image_url,
                $attachment_id
            )
        ) {
            return [];
        }

        $ratio = round( $natural_width / $rendered_width, 2 );
        $metadata = wp_get_attachment_metadata( $attachment_id );

        if (
            $ratio <= 0
            || $ratio > self::MAX_FRONTEND_ANALYSIS_RATIO
            || ( ! empty( $metadata['width'] )
                && $natural_width > (int) $metadata['width'] )
        ) {
            return [];
        }

        $page_url = esc_url_raw( $item['page_url'] ?? '' );

        if ( ! $this->is_valid_page_url( $page_url ) ) {
            $page_url = get_permalink( $post_id );
        }

        return [
            'attachment_id' => $attachment_id,
            'post_id' => $post_id,
            'rendered_width' => $rendered_width,
            'natural_width' => $natural_width,
            'ratio' => $ratio,
            'page_url' => $page_url,
        ];
    }

    private function is_valid_image_attachment( $attachment_id ) {

        return $attachment_id
            && 'attachment' === get_post_type( $attachment_id )
            && wp_attachment_is_image( $attachment_id );
    }

    private function is_valid_image_url( $image_url, $attachment_id = 0 ) {

        $parts = wp_parse_url( $image_url );
        $path = $parts['path'] ?? '';

        if (
            empty( $parts['scheme'] )
            || empty( $parts['host'] )
            || ! in_array(
                strtolower( $parts['scheme'] ),
                [ 'http', 'https' ],
                true
            )
            || preg_match( '/\\.svg$/i', $path )
            || ! preg_match(
                '/\\.(jpe?g|png|gif|webp|avif)$/i',
                $path
            )
        ) {
            return false;
        }

        foreach ( $this->get_upload_base_urls() as $base_url ) {
            if ( 0 === strpos( $image_url, $base_url . '/' ) ) {
                return true;
            }
        }

        if ( $attachment_id ) {
            $attachment_parts = wp_parse_url(
                wp_get_attachment_url( $attachment_id )
            );

            return ! empty( $attachment_parts['host'] )
                && strtolower( $attachment_parts['host'] )
                    === strtolower( $parts['host'] );
        }

        return false;
    }

    private function is_valid_page_url( $page_url ) {

        $page_parts = wp_parse_url( $page_url );
        $site_parts = wp_parse_url( home_url( '/' ) );

        return ! empty( $page_parts['host'] )
            && ! empty( $site_parts['host'] )
            && ! empty( $page_parts['scheme'] )
            && in_array(
                strtolower( $page_parts['scheme'] ),
                [ 'http', 'https' ],
                true
            )
            && strtolower( $page_parts['host'] )
                === strtolower( $site_parts['host'] );
    }

    private function resolve_attachment_url( $image_url ) {

        $lookup_url = strtok( $image_url, '?' );

        $cached = get_transient(
            'velocipix_frontend_url_' . md5( $lookup_url )
        );

        if ( is_array( $cached ) && isset( $cached['attachment_id'] ) ) {
            return absint( $cached['attachment_id'] );
        }

        $attachment_id = attachment_url_to_postid( $lookup_url );

        if (
            ! $attachment_id
            && preg_match( '/\\.(avif|webp)$/i', $lookup_url )
        ) {
            $original_base_url = preg_replace(
                '/\\.(avif|webp)$/i',
                '',
                $lookup_url
            );

            foreach ( [ '.jpg', '.jpeg', '.png', '.gif' ] as $extension ) {
                $attachment_id = attachment_url_to_postid(
                    $original_base_url . $extension
                );

                if ( $attachment_id ) {
                    break;
                }
            }
        }

        if ( $attachment_id ) {
            set_transient(
                'velocipix_frontend_url_' . md5( $lookup_url ),
                [ 'attachment_id' => $attachment_id ],
                self::FRONTEND_ANALYSIS_RESOLUTION_TTL
            );
        }

        return $attachment_id;
    }

    private function is_attachment_allowed_for_post(
        $post_id,
        $attachment_id
    ) {

        if (
            (int) get_post_field( 'post_parent', $attachment_id )
            === (int) $post_id
            || (int) get_post_thumbnail_id( $post_id )
                === (int) $attachment_id
        ) {
            return true;
        }

        if ( ! isset( $this->post_attachment_cache[ $post_id ] ) ) {
            $attachment_ids = $this->analyzer->get_elementor_image_ids(
                $post_id
            );
            $content = get_post_field( 'post_content', $post_id );
            $matches = [];

            preg_match_all(
                '/(?:wp-image-|attachment_)([0-9]+)/',
                $content,
                $matches
            );

            if ( ! empty( $matches[1] ) ) {
                $attachment_ids = array_merge(
                    $attachment_ids,
                    array_map( 'absint', $matches[1] )
                );
            }

            $this->post_attachment_cache[ $post_id ] = array_flip(
                array_unique(
                    array_map( 'absint', $attachment_ids )
                )
            );
        }

        return isset(
            $this->post_attachment_cache[ $post_id ][ $attachment_id ]
        );
    }

    private function is_url_for_attachment(
        $image_url,
        $attachment_id
    ) {

        $attachment_url = wp_get_attachment_url( $attachment_id );

        if ( empty( $attachment_url ) ) {
            return false;
        }

        $image_parts = wp_parse_url(
            strtok( $image_url, '?' )
        );
        $attachment_parts = wp_parse_url( $attachment_url );

        if (
            empty( $image_parts['host'] )
            || empty( $attachment_parts['host'] )
            || strtolower( $image_parts['host'] )
                !== strtolower( $attachment_parts['host'] )
        ) {
            return false;
        }

        $image_file = basename( $image_parts['path'] ?? '' );
        $attachment_file = basename( $attachment_parts['path'] ?? '' );
        $allowed_files = [
            pathinfo( $attachment_file, PATHINFO_FILENAME ),
        ];
        $metadata = wp_get_attachment_metadata( $attachment_id );

        if ( ! empty( $metadata['sizes'] ) ) {
            foreach ( $metadata['sizes'] as $size ) {
                if ( ! empty( $size['file'] ) ) {
                    $allowed_files[] = pathinfo(
                        $size['file'],
                        PATHINFO_FILENAME
                    );
                }
            }
        }

        $image_base = pathinfo(
            $image_file,
            PATHINFO_FILENAME
        );

        return in_array(
            $image_base,
            array_unique( $allowed_files ),
            true
        );
    }

    private function get_upload_base_urls( $base_url = '' ) {

        if ( ! $base_url ) {
            $upload_dir = wp_upload_dir();
            $base_url = $upload_dir['baseurl'];
        }

        $base_urls = [ untrailingslashit( $base_url ) ];

        if ( 0 === strpos( $base_url, 'http://' ) ) {
            $base_urls[] = 'https://' . substr( $base_url, 7 );
        } elseif ( 0 === strpos( $base_url, 'https://' ) ) {
            $base_urls[] = 'http://' . substr( $base_url, 8 );
        }

        return array_unique( $base_urls );
    }

    private function get_background_attachment_hosts(
        array $background_attachments
    ) {

        $hosts = [];

        foreach ( array_unique( $background_attachments ) as $attachment_id ) {
            $attachment_parts = wp_parse_url(
                wp_get_attachment_url( absint( $attachment_id ) )
            );

            if ( ! empty( $attachment_parts['host'] ) ) {
                $hosts[] = strtolower( $attachment_parts['host'] );
            }
        }

        return array_values( array_unique( $hosts ) );
    }

    private function is_elementor_available() {

        return did_action( 'elementor/loaded' )
            && class_exists( '\\Elementor\\Plugin' )
            && ! empty( \Elementor\Plugin::$instance )
            && ! empty( \Elementor\Plugin::$instance->documents );
    }
}
