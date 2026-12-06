<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class VelociPix_Frontend_Storage {

    const SCHEMA_VERSION = '1';
    const SCHEMA_OPTION = 'velocipix_frontend_analysis_db_version';
    const CLEANUP_HOOK = 'velocipix_frontend_analysis_cleanup';

    private $table_name;
    private $table_exists = null;

    public function __construct() {

        global $wpdb;

        $this->table_name =
            $wpdb->prefix .
            'velocipix_frontend_analysis';

        add_action(
            'init',
            [ $this, 'maybe_upgrade' ]
        );

        add_action(
            self::CLEANUP_HOOK,
            [ $this, 'delete_expired_analysis' ]
        );
    }

    public function maybe_upgrade() {

        if (
            self::SCHEMA_VERSION
            !==
            get_option( self::SCHEMA_OPTION )
            || ! $this->has_table()
        ) {
            $this->install_table();
            return;
        }

        $this->schedule_cleanup();
    }

    public function install_table() {

        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$this->table_name} (
            post_id bigint(20) unsigned NOT NULL,
            attachment_id bigint(20) unsigned NOT NULL,
            rendered_width int(10) unsigned NOT NULL,
            natural_width int(10) unsigned NOT NULL,
            ratio decimal(10,2) NOT NULL,
            page_url text NOT NULL,
            updated_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            PRIMARY KEY  (post_id,attachment_id),
            KEY expires_at (expires_at),
            KEY attachment_id (attachment_id)
        ) {$charset_collate};";

        $suppress_errors = $wpdb->suppress_errors( true );

        dbDelta( $sql );

        $wpdb->suppress_errors( $suppress_errors );

        $this->table_exists = null;

        if ( ! $this->has_table() ) {
            return false;
        }

        update_option(
            self::SCHEMA_OPTION,
            self::SCHEMA_VERSION,
            false
        );

        $this->schedule_cleanup();

        return true;
    }

    public function schedule_cleanup() {

        if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
            wp_schedule_event(
                time() + HOUR_IN_SECONDS,
                'hourly',
                self::CLEANUP_HOOK
            );
        }
    }

    public function save_frontend_analysis( array $records ) {

        global $wpdb;

        if ( empty( $records ) ) {
            return 0;
        }

        if ( ! $this->has_table() ) {
            return false;
        }

        $updated_at = current_time( 'mysql', true );
        $expires_at = gmdate(
            'Y-m-d H:i:s',
            time() + HOUR_IN_SECONDS
        );
        $placeholders = [];
        $values = [];

        foreach ( $records as $record ) {

            $placeholders[] =
                '(%d, %d, %d, %d, %f, %s, %s, %s)';

            $values[] = (int) $record['post_id'];
            $values[] = (int) $record['attachment_id'];
            $values[] = (int) $record['rendered_width'];
            $values[] = (int) $record['natural_width'];
            $values[] = (float) $record['ratio'];
            $values[] = $record['page_url'];
            $values[] = $updated_at;
            $values[] = $expires_at;
        }

        $sql = "INSERT INTO {$this->table_name}
            ( post_id, attachment_id, rendered_width, natural_width, ratio, page_url, updated_at, expires_at )
            VALUES " . implode( ', ', $placeholders ) . "
            ON DUPLICATE KEY UPDATE
                rendered_width = VALUES(rendered_width),
                natural_width = VALUES(natural_width),
                ratio = VALUES(ratio),
                page_url = VALUES(page_url),
                updated_at = VALUES(updated_at),
                expires_at = VALUES(expires_at)";

        return $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic placeholders are generated for each record, and all values are passed through wpdb::prepare().
            $wpdb->prepare( $sql, $values )
        );
    }

    public function get_frontend_analysis(
        $post_id,
        $attachment_id
    ) {

        global $wpdb;

        if ( ! $this->has_table() ) {
            return $this->get_legacy_analysis(
                $post_id,
                $attachment_id
            );
        }

        $record = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT post_id, attachment_id, rendered_width, natural_width, ratio, page_url, updated_at, expires_at
                FROM {$this->table_name}
                WHERE post_id = %d
                AND attachment_id = %d
                AND expires_at > %s",
                $post_id,
                $attachment_id,
                current_time( 'mysql', true )
            ),
            ARRAY_A
        );

        if ( is_array( $record ) ) {
            return $record;
        }

        return $this->get_legacy_analysis(
            $post_id,
            $attachment_id
        );
    }

    public function get_frontend_analysis_for_post( $post_id ) {

        global $wpdb;

        if ( ! $this->has_table() ) {
            return $this->merge_legacy_records(
                [],
                $post_id
            );
        }

        $records = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT post_id, attachment_id, rendered_width, natural_width, ratio, page_url, updated_at, expires_at
                FROM {$this->table_name}
                WHERE post_id = %d
                AND expires_at > %s",
                $post_id,
                current_time( 'mysql', true )
            ),
            ARRAY_A
        );

        return $this->merge_legacy_records(
            is_array( $records ) ? $records : [],
            $post_id
        );
    }

    public function get_frontend_analysis_for_attachment( $attachment_id ) {

        global $wpdb;

        if ( ! $this->has_table() ) {
            return $this->merge_legacy_records(
                [],
                0,
                $attachment_id
            );
        }

        $records = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT post_id, attachment_id, rendered_width, natural_width, ratio, page_url, updated_at, expires_at
                FROM {$this->table_name}
                WHERE attachment_id = %d
                AND expires_at > %s",
                $attachment_id,
                current_time( 'mysql', true )
            ),
            ARRAY_A
        );

        return $this->merge_legacy_records(
            is_array( $records ) ? $records : [],
            0,
            $attachment_id
        );
    }

    public function delete_expired_analysis() {

        global $wpdb;

        if ( ! $this->has_table() ) {
            return false;
        }

        return $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->table_name} WHERE expires_at <= %s",
                current_time( 'mysql', true )
            )
        );
    }

    private function get_legacy_analysis(
        $post_id,
        $attachment_id
    ) {

        $legacy = get_transient(
            'velocipix_frontend_analysis'
        );
        $key = (int) $post_id . ':' . (int) $attachment_id;

        if (
            is_array( $legacy )
            &&
            ! empty( $legacy[ $key ] )
        ) {
            return $legacy[ $key ];
        }

        return [];
    }

    private function merge_legacy_records(
        array $records,
        $post_id = 0,
        $attachment_id = 0
    ) {

        $merged = [];

        foreach ( $records as $record ) {

            if (
                ! is_array( $record )
                || empty( $record['post_id'] )
                || empty( $record['attachment_id'] )
                || ! is_scalar( $record['post_id'] )
                || ! is_scalar( $record['attachment_id'] )
            ) {
                continue;
            }

            $record_post_id = absint( $record['post_id'] );
            $record_attachment_id = absint( $record['attachment_id'] );

            if ( ! $record_post_id || ! $record_attachment_id ) {
                continue;
            }

            $key = $record_post_id . ':' .
                $record_attachment_id;
            $merged[ $key ] = $record;
        }

        $legacy = get_transient(
            'velocipix_frontend_analysis'
        );

        if ( ! is_array( $legacy ) ) {
            return array_values( $merged );
        }

        foreach ( $legacy as $key => $record ) {

            if (
                ! is_array( $record )
                || empty( $record['post_id'] )
                || empty( $record['attachment_id'] )
                || ! is_scalar( $record['post_id'] )
                || ! is_scalar( $record['attachment_id'] )
            ) {
                continue;
            }

            $record_post_id = absint( $record['post_id'] );
            $record_attachment_id = absint( $record['attachment_id'] );

            if (
                ! $record_post_id
                || ! $record_attachment_id
                ||
                ( $post_id && $record_post_id !== (int) $post_id )
                ||
                ( $attachment_id && $record_attachment_id !== (int) $attachment_id )
            ) {
                continue;
            }

            $legacy_key = $record_post_id . ':' . $record_attachment_id;

            if ( isset( $merged[ $legacy_key ] ) ) {
                continue;
            }

            $merged[ $legacy_key ] = $record;
        }

        return array_values( $merged );
    }

    private function has_table() {

        global $wpdb;

        if ( null !== $this->table_exists ) {
            return $this->table_exists;
        }

        $suppress_errors = $wpdb->suppress_errors( true );

        $table_name = $wpdb->get_var(
            $wpdb->prepare(
                'SHOW TABLES LIKE %s',
                $wpdb->esc_like( $this->table_name )
            )
        );

        $wpdb->suppress_errors( $suppress_errors );

        $this->table_exists =
            $this->table_name === $table_name;

        return $this->table_exists;
    }
}
