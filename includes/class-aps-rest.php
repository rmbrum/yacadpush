<?php
if ( ! defined( 'ABSPATH' ) ) exit;
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * REST routes to load the database from outside, when the database itself is not reachable
 * (for instance, a hosting provider whose MySQL accepts only local connections):
 *
 *   GET  /wp-json/yacadpush/v1/status   connection, schema, number of publications, limits
 *   POST /wp-json/yacadpush/v1/import   body: the intermediate JSON; like json_to_db.py --update
 *                                       (and --prune with prune=true)
 *   POST /wp-json/yacadpush/v1/prune    body: {"entries": [{"doi": ...} | {"url": ...}, ...]};
 *                                       the last step of an import sent in parts
 *
 * Parameters (query string): dry_run, prune, prune_max (percent, default 10), force.
 *
 * Every route needs the `yacadpush_import` capability (filter `yacadpush_import_capability`),
 * which no role has by default: an administrator grants it to one user, usually a robot user
 * that authenticates with an application password (HTTP Basic over HTTPS).
 *
 * HTTP status: 200 when everything went through (exit_code 0), 422 when some entries failed
 * (exit_code 1; the others were written), 409 when prune stopped at the safety limit (exit_code 2;
 * the imported entries were written) or the schema is missing, 400 for a malformed body,
 * 503 when the database is unreachable or another import is running. The body always holds the report.
 *
 * @package    Academic_Publications_Showcase
 * @subpackage Academic_Publications_Showcase/includes
 */
class ACADPUSH_REST {

    const NS = 'yacadpush/v1';

    /** @var string Option name of the plugin settings. */
    private $plugin_name;

    /** @var string */
    private $version;

    public function __construct( $plugin_name, $version ) {
        $this->plugin_name = $plugin_name;
        $this->version     = $version;
    }

    /** The capability that opens the import routes. */
    public static function capability(): string {
        return (string) apply_filters( 'yacadpush_import_capability', 'yacadpush_import' );
    }

    public function register_routes() {
        $common = [
            'dry_run'   => [ 'type' => 'boolean', 'default' => false, 'description' => 'Report what would change without writing.' ],
            'force'     => [ 'type' => 'boolean', 'default' => false, 'description' => 'Prune even above prune_max.' ],
            'prune_max' => [ 'type' => 'number', 'default' => 10, 'minimum' => 0, 'maximum' => 100, 'description' => 'Safety stop of prune, in percent of the publications.' ],
        ];
        register_rest_route( self::NS, '/status', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'status' ],
            'permission_callback' => [ $this, 'permission' ],
        ] );
        register_rest_route( self::NS, '/import', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'import' ],
            'permission_callback' => [ $this, 'permission' ],
            'args'                => $common + [
                'prune' => [ 'type' => 'boolean', 'default' => false, 'description' => 'Also delete the publications that are not in the body.' ],
            ],
        ] );
        register_rest_route( self::NS, '/prune', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'prune' ],
            'permission_callback' => [ $this, 'permission' ],
            'args'                => $common,
        ] );
    }

    public function permission() {
        if ( current_user_can( self::capability() ) ) {
            return true;
        }
        return new WP_Error(
            'rest_forbidden',
            'Sorry, you are not allowed to import publications.',
            [ 'status' => rest_authorization_required_code() ]
        );
    }

    /** @return ACADPUSH_DB|WP_REST_Response */
    private function open_db() {
        $options = get_option( $this->plugin_name );
        $db      = new ACADPUSH_DB();
        if ( ! $db->connect( is_array( $options ) ? $options : [] ) ) {
            return new WP_REST_Response( [ 'exit_code' => 1, 'message' => 'Database connection failed: ' . $db->connect_error ], 503 );
        }
        return $db;
    }

    private static function bytes( $ini ): int {
        $v = trim( (string) $ini );
        if ( $v === '' ) {
            return 0;
        }
        $n = (int) $v;
        switch ( strtolower( substr( $v, -1 ) ) ) {
            case 'g': $n *= 1024;
            // no break
            case 'm': $n *= 1024;
            // no break
            case 'k': $n *= 1024;
        }
        return $n;
    }

    public function status( WP_REST_Request $request ) {
        $db = $this->open_db();
        if ( $db instanceof WP_REST_Response ) {
            return $db;
        }
        $schema = $db->schema_status();
        $count  = null;
        if ( $schema['ok'] ) {
            $res   = $db->connection()->query( 'SELECT COUNT(*) FROM ' . $db->table( 'publications' ) );
            $count = $res ? (int) $res->fetch_row()[0] : null;
        }
        $data = [
            'plugin_version' => $this->version,
            'table_prefix'   => $db->prefix(),
            'schema'         => $schema,
            'publications'   => $count,
            'data_version'   => $schema['ok'] ? $db->data_version() : '',
            'limits'         => [
                'post_max_size' => self::bytes( ini_get( 'post_max_size' ) ),
                'memory_limit'  => self::bytes( ini_get( 'memory_limit' ) ),
            ],
        ];
        $db->close();
        return new WP_REST_Response( $data, 200 );
    }

    /**
     * Entries of the request body, or an error response. The body is the intermediate JSON
     * ({"format_version": "1.x", "entries": [...]}); only "entries" is required.
     *
     * @return array|WP_REST_Response
     */
    private function entries( WP_REST_Request $request ) {
        $body = $request->get_json_params();
        if ( ! is_array( $body ) ) {
            $length = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
            $max    = self::bytes( ini_get( 'post_max_size' ) );
            if ( $request->get_body() === '' && $max > 0 && $length > $max ) {
                return new WP_REST_Response( [
                    'exit_code' => 1,
                    'message'   => sprintf( 'The body (%d bytes) is larger than post_max_size (%d bytes). Send the entries in parts, or leave out ieee_raw and crossref_raw.', $length, $max ),
                ], 413 );
            }
            return new WP_REST_Response( [ 'exit_code' => 1, 'message' => 'The body must be JSON (Content-Type: application/json) with an "entries" list.' ], 400 );
        }
        if ( isset( $body['format_version'] ) && strpos( (string) $body['format_version'], '1.' ) !== 0 ) {
            return new WP_REST_Response( [ 'exit_code' => 1, 'message' => 'Unsupported format_version ' . $body['format_version'] . ' (this plugin reads 1.x).' ], 400 );
        }
        if ( ! isset( $body['entries'] ) || ! is_array( $body['entries'] ) ) {
            return new WP_REST_Response( [ 'exit_code' => 1, 'message' => 'The body has no "entries" list.' ], 400 );
        }
        return array_values( $body['entries'] );
    }

    private function options( WP_REST_Request $request, bool $prune ): array {
        return [
            'dry_run'   => (bool) $request->get_param( 'dry_run' ),
            'prune'     => $prune,
            'prune_max' => (float) $request->get_param( 'prune_max' ),
            'force'     => (bool) $request->get_param( 'force' ),
        ];
    }

    public function import( WP_REST_Request $request ) {
        return $this->run( $request, false );
    }

    public function prune( WP_REST_Request $request ) {
        return $this->run( $request, true );
    }

    private function run( WP_REST_Request $request, bool $prune_only ) {
        $entries = $this->entries( $request );
        if ( $entries instanceof WP_REST_Response ) {
            return $entries;
        }
        $db = $this->open_db();
        if ( $db instanceof WP_REST_Response ) {
            return $db;
        }
        $schema = $db->schema_status();
        if ( ! $schema['ok'] ) {
            $db->close();
            return new WP_REST_Response( [
                'exit_code' => 1,
                'schema'    => $schema,
                'message'   => $schema['tables_missing']
                    ? 'Missing tables: ' . implode( ', ', $schema['tables_missing'] ) . '. Create them in Settings > Publications > Local Database.'
                    : 'The tables predate 2.6.0: run migrations/2.6.0.sql once.',
            ], 409 );
        }

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        ignore_user_abort( true );

        $opt      = $this->options( $request, ! $prune_only && (bool) $request->get_param( 'prune' ) );
        $importer = new ACADPUSH_Importer( $db );
        try {
            $report = $prune_only ? $importer->prune_only( $entries, $opt ) : $importer->import( $entries, $opt );
        } catch ( Throwable $e ) {
            $db->close();
            return new WP_REST_Response( [ 'exit_code' => 1, 'message' => 'Import failed: ' . $e->getMessage() ], 500 );
        }
        if ( ! empty( $report['busy'] ) ) {
            $db->close();
            return new WP_REST_Response( $report, 503 );
        }
        $report['data_version'] = $db->data_version();
        $db->close();

        $status = [ 0 => 200, 1 => 422, 2 => 409 ];
        return new WP_REST_Response( $report, isset( $status[ $report['exit_code'] ] ) ? $status[ $report['exit_code'] ] : 500 );
    }
}
