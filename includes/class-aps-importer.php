<?php
if ( ! defined( 'ABSPATH' ) ) exit;
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Loads the intermediate JSON (the format read by tools/json_to_db.py) into the plugin's
 * tables, from PHP. Behaves like `json_to_db.py --update [--prune]`:
 *
 *   - an entry is identified by its `doi` or, without a DOI, by its `url`; it is looked up
 *     by DOI first, then by URL, so a work that gains a DOI keeps its row;
 *   - a new entry is inserted, an existing one is rewritten (with its authors, keywords,
 *     related identifiers, communities and files); an entry whose stored data is already
 *     identical is left untouched and counted as "unchanged";
 *   - each entry is written in a transaction of its own: a bad entry is reported and the
 *     others still load;
 *   - prune deletes the publications that share no DOI or URL with the given entries, with
 *     the same safety stop as --prune-max (default 10% of the table) unless `force` is given.
 *
 * Only the plugin's tables (ACADPUSH_DB::TABLES, with the configured prefix) are written.
 *
 * Exit codes, as in json_to_db.py: 0 ok, 1 some entry failed (or a request error),
 * 2 prune stopped by the safety limit.
 *
 * @package    Academic_Publications_Showcase
 * @subpackage Academic_Publications_Showcase/includes
 */
class ACADPUSH_Importer {

    /** Child tables, deleted explicitly before their publication (in case foreign keys are missing). */
    const CHILD_TABLES = [ 'authors', 'keywords', 'related_identifiers', 'communities', 'files' ];

    /** Columns of `publications` written from an entry (imported_at is added on write). */
    const FIELDS = [
        'doi', 'url', 'zenodo_deposit_id', 'zenodo_doi', 'zenodo_deposit_url', 'title', 'description',
        'upload_type', 'publication_date', 'publisher', 'journal_title', 'journal_volume', 'journal_issue',
        'journal_pages', 'issn', 'conference_title', 'conference_place', 'conference_dates', 'isbn',
        'access_right', 'embargo_date', 'access_conditions', 'ieee_html_url', 'ieee_pdf_url', 'status',
        'error_message', 'collected_at',
    ];

    /** Columns of each child table, in comparison order. */
    const CHILD_COLUMNS = [
        'authors'             => [ 'position', 'full_name', 'affiliation', 'orcid', 'email' ],
        'keywords'            => [ 'keyword' ],
        'related_identifiers' => [ 'identifier', 'relation', 'resource_type' ],
        'communities'         => [ 'community_id' ],
        'files'               => [ 'position', 'label', 'name', 'url', 'size_bytes' ],
    ];

    /** Order of the rows of each child table (the order they were written in). */
    const CHILD_ORDER = [
        'authors'             => 'position, id',
        'keywords'            => 'id',
        'related_identifiers' => 'id',
        'communities'         => 'id',
        'files'               => 'position, id',
    ];

    /** @var ACADPUSH_DB */
    private $db;

    /** @var mysqli */
    private $c;

    /** @var array<string,mysqli_stmt> Prepared statements by SQL. */
    private $stmts = [];

    /** @var array<string,int> Lowercased DOI => publication id. */
    private $by_doi = [];

    /** @var array<string,int> Lowercased URL => publication id. */
    private $by_url = [];

    /** @var array<int,array> Publication id => ['row' => normalized fields, 'children' => [...]]. */
    private $stored = [];

    public function __construct( ACADPUSH_DB $db ) {
        $this->db = $db;
        $this->c  = $db->connection();
    }

    // -------------------------------------------------------------------------
    // Identity
    // -------------------------------------------------------------------------

    /** [doi, url] of an entry, null when absent. */
    public static function ids( $entry ): array {
        if ( ! is_array( $entry ) ) {
            return [ null, null ];
        }
        $doi = isset( $entry['doi'] ) && is_scalar( $entry['doi'] ) ? trim( (string) $entry['doi'] ) : '';
        $url = isset( $entry['url'] ) && is_scalar( $entry['url'] ) ? trim( (string) $entry['url'] ) : '';
        return [ $doi !== '' ? $doi : null, $url !== '' ? $url : null ];
    }

    /**
     * Identity keys: a row and an entry are the same work when they share one. Both are
     * compared case-insensitively, like the unique keys of the table (utf8mb4_unicode_ci).
     */
    public static function keys( $doi, $url ): array {
        $keys = [];
        if ( $doi !== null && $doi !== '' ) {
            $keys[] = 'doi:' . self::lower( $doi );
        }
        if ( $url !== null && $url !== '' ) {
            $keys[] = 'url:' . self::lower( $url );
        }
        return $keys;
    }

    private static function lower( string $s ): string {
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
    }

    private static function cut( $s, int $len ): string {
        $s = (string) $s;
        return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $len, 'UTF-8' ) : substr( $s, 0, $len );
    }

    // -------------------------------------------------------------------------
    // Entry -> rows (the same mapping as json_to_db.py)
    // -------------------------------------------------------------------------

    /** A scalar value as stored: null, or a string. Arrays and objects are an error. */
    private static function scalar( $value, string $field ) {
        if ( $value === null ) {
            return null;
        }
        if ( is_bool( $value ) ) {
            return $value ? '1' : '0';
        }
        if ( ! is_scalar( $value ) ) {
            throw new InvalidArgumentException( "field \"$field\" must be a string or a number" );
        }
        return (string) $value;
    }

    /** 'YYYY' and 'YYYY-MM' become a full date, a timestamp keeps its date part. */
    private static function parse_date( $value ) {
        if ( $value === null || $value === '' ) {
            return null;
        }
        $parts = explode( '-', (string) $value );
        if ( count( $parts ) === 1 ) {
            return $parts[0] . '-01-01';
        }
        if ( count( $parts ) === 2 ) {
            return $parts[0] . '-' . $parts[1] . '-01';
        }
        return substr( (string) $value, 0, 10 );
    }

    /** [html, pdf] IEEE Xplore links among the related identifiers. */
    private static function ieee_links( array $related ): array {
        $html = '';
        $pdf  = '';
        foreach ( $related as $ri ) {
            if ( ! is_array( $ri ) ) {
                continue;
            }
            $ident = isset( $ri['identifier'] ) ? (string) $ri['identifier'] : '';
            if ( strpos( $ident, 'ieeexplore.ieee.org' ) === false ) {
                continue;
            }
            $rel = isset( $ri['relation'] ) ? (string) $ri['relation'] : '';
            if ( $rel === 'isIdenticalTo' || strpos( $ident, '/stamp/' ) !== false || substr( strtolower( $ident ), -4 ) === '.pdf' ) {
                $pdf = $pdf !== '' ? $pdf : $ident;
            } else {
                $html = $html !== '' ? $html : $ident;
            }
        }
        return [ $html, $pdf ];
    }

    /** A list field of the metadata: missing or null is an empty list, anything else must be a list. */
    private static function items( array $meta, string $field ): array {
        if ( ! isset( $meta[ $field ] ) ) {
            return [];
        }
        if ( ! is_array( $meta[ $field ] ) ) {
            throw new InvalidArgumentException( "field \"$field\" must be a list" );
        }
        return array_values( $meta[ $field ] );
    }

    /**
     * Rows for one entry: the publication fields and the child rows, all normalized to
     * null|string so they compare with what the database returns.
     *
     * @return array{row:array<string,?string>,children:array<string,array<int,array<int,?string>>>}
     */
    private function rows_for( array $entry, $doi, $url ): array {
        $meta = isset( $entry['zenodo_metadata'] ) ? $entry['zenodo_metadata'] : [];
        if ( ! is_array( $meta ) ) {
            throw new InvalidArgumentException( 'zenodo_metadata must be an object' );
        }
        $get = function ( string $field ) use ( $meta ) {
            return self::scalar( isset( $meta[ $field ] ) ? $meta[ $field ] : null, $field );
        };
        $related = self::items( $meta, 'related_identifiers' );
        list( $ieee_html, $ieee_pdf ) = self::ieee_links( $related );

        $collected_at = null;
        if ( ! empty( $entry['collected_at'] ) && is_string( $entry['collected_at'] ) ) {
            $dt = date_create( $entry['collected_at'] );
            $collected_at = $dt ? $dt->format( 'Y-m-d H:i:s' ) : null;
        }
        $pub_date = $get( 'publication_date' );
        $upload   = $get( 'upload_type' );
        $access   = $get( 'access_right' );

        $row = [
            'doi'                => $doi,
            'url'                => $url,
            'zenodo_deposit_id'  => self::scalar( isset( $entry['zenodo_deposit_id'] ) ? $entry['zenodo_deposit_id'] : null, 'zenodo_deposit_id' ),
            'zenodo_doi'         => self::scalar( isset( $entry['zenodo_doi'] ) ? $entry['zenodo_doi'] : null, 'zenodo_doi' ),
            'zenodo_deposit_url' => self::scalar( isset( $entry['zenodo_deposit_url'] ) ? $entry['zenodo_deposit_url'] : null, 'zenodo_deposit_url' ),
            'title'              => self::cut( $get( 'title' ), 65535 ),
            'description'        => $get( 'description' ),
            'upload_type'        => $upload !== null ? $upload : 'publication',
            'publication_date'   => $pub_date !== '' ? $pub_date : null,
            'publisher'          => $get( 'publisher' ),
            'journal_title'      => $get( 'journal_title' ),
            'journal_volume'     => $get( 'journal_volume' ),
            'journal_issue'      => $get( 'journal_issue' ),
            'journal_pages'      => $get( 'journal_pages' ),
            'issn'               => $get( 'issn' ),
            'conference_title'   => $get( 'conference_title' ),
            'conference_place'   => $get( 'conference_place' ),
            'conference_dates'   => $get( 'conference_dates' ),
            'isbn'               => $get( 'isbn' ),
            'access_right'       => $access !== null ? $access : 'open',
            'embargo_date'       => self::parse_date( $get( 'embargo_date' ) ),
            'access_conditions'  => $get( 'access_conditions' ),
            'ieee_html_url'      => $ieee_html !== '' ? $ieee_html : null,
            'ieee_pdf_url'       => $ieee_pdf !== '' ? $ieee_pdf : null,
            'status'             => isset( $entry['status'] ) ? self::scalar( $entry['status'], 'status' ) : 'pending',
            'error_message'      => self::scalar( isset( $entry['error'] ) ? $entry['error'] : null, 'error' ),
            'collected_at'       => $collected_at,
        ];

        $children = [
            'authors'             => [],
            'keywords'            => [],
            'related_identifiers' => [],
            'communities'         => [],
            'files'               => [],
        ];
        foreach ( self::items( $meta, 'creators' ) as $pos => $cr ) {
            if ( ! is_array( $cr ) ) {
                throw new InvalidArgumentException( 'each creator must be an object' );
            }
            $children['authors'][] = [
                (string) $pos,
                (string) self::scalar( isset( $cr['name'] ) ? $cr['name'] : '', 'creators.name' ),
                self::scalar( isset( $cr['affiliation'] ) ? $cr['affiliation'] : null, 'creators.affiliation' ),
                self::scalar( isset( $cr['orcid'] ) ? $cr['orcid'] : null, 'creators.orcid' ),
                self::scalar( isset( $cr['email'] ) ? $cr['email'] : null, 'creators.email' ),
            ];
        }
        foreach ( self::items( $meta, 'keywords' ) as $kw ) {
            $kw = self::scalar( $kw, 'keywords' );
            if ( $kw !== null && $kw !== '' ) {
                $children['keywords'][] = [ self::cut( $kw, 512 ) ];
            }
        }
        foreach ( $related as $ri ) {
            if ( ! is_array( $ri ) ) {
                throw new InvalidArgumentException( 'each related identifier must be an object' );
            }
            $children['related_identifiers'][] = [
                self::cut( self::scalar( isset( $ri['identifier'] ) ? $ri['identifier'] : '', 'related_identifiers.identifier' ), 1024 ),
                (string) self::scalar( isset( $ri['relation'] ) ? $ri['relation'] : '', 'related_identifiers.relation' ),
                self::scalar( isset( $ri['resource_type'] ) ? $ri['resource_type'] : null, 'related_identifiers.resource_type' ),
            ];
        }
        foreach ( self::items( $meta, 'communities' ) as $comm ) {
            $cid = is_array( $comm ) && isset( $comm['identifier'] ) ? self::scalar( $comm['identifier'], 'communities.identifier' ) : null;
            if ( $cid !== null && $cid !== '' ) {
                $children['communities'][] = [ $cid ];
            }
        }
        $files = isset( $entry['files'] ) && $entry['files'] !== null ? $entry['files'] : [];
        if ( ! is_array( $files ) ) {
            throw new InvalidArgumentException( 'files must be a list' );
        }
        foreach ( array_values( $files ) as $pos => $f ) {
            if ( ! is_array( $f ) ) {
                throw new InvalidArgumentException( 'each file must be an object' );
            }
            $furl = trim( (string) self::scalar( isset( $f['url'] ) ? $f['url'] : '', 'files.url' ) );
            if ( $furl === '' ) {
                continue;
            }
            $label = self::cut( self::scalar( isset( $f['label'] ) ? $f['label'] : '', 'files.label' ), 255 );
            $name  = self::cut( self::scalar( isset( $f['name'] ) ? $f['name'] : '', 'files.name' ), 512 );
            $size  = isset( $f['size'] ) && ( is_int( $f['size'] ) || is_float( $f['size'] ) ) && $f['size'] >= 0 ? (string) (int) $f['size'] : null;
            $children['files'][] = [
                (string) $pos,
                $label !== '' ? $label : null,
                $name !== '' ? $name : null,
                self::cut( $furl, 1024 ),
                $size,
            ];
        }
        return [ 'row' => $row, 'children' => $children ];
    }

    // -------------------------------------------------------------------------
    // Database helpers
    // -------------------------------------------------------------------------

    /** Run a statement with string parameters (null binds as NULL). */
    private function run( string $sql, array $params = [] ): mysqli_stmt {
        if ( ! isset( $this->stmts[ $sql ] ) ) {
            $this->stmts[ $sql ] = $this->c->prepare( $sql );
        }
        $stmt = $this->stmts[ $sql ];
        if ( $params ) {
            $params = array_values( $params );
            $stmt->bind_param( str_repeat( 's', count( $params ) ), ...$params );
        }
        $stmt->execute();
        return $stmt;
    }

    private static function norm( $v ) {
        return $v === null ? null : (string) $v;
    }

    /** Index the stored publications by DOI and URL, and keep their data for comparison. */
    private function load_stored(): void {
        $this->by_doi = [];
        $this->by_url = [];
        $this->stored = [];
        $cols = 'id, `' . implode( '`, `', self::FIELDS ) . '`';
        $res  = $this->c->query( "SELECT $cols FROM " . $this->db->table( 'publications' ) );
        while ( $row = $res->fetch_assoc() ) {
            $id = (int) $row['id'];
            unset( $row['id'] );
            $this->stored[ $id ] = [
                'row'      => array_map( [ __CLASS__, 'norm' ], $row ),
                'children' => array_fill_keys( array_keys( self::CHILD_COLUMNS ), [] ),
            ];
            $this->index( $id, $row['doi'], $row['url'] );
        }
        foreach ( self::CHILD_COLUMNS as $table => $cols ) {
            $res = $this->c->query(
                'SELECT publication_id, `' . implode( '`, `', $cols ) . '` FROM ' . $this->db->table( $table )
                . ' ORDER BY publication_id, ' . self::CHILD_ORDER[ $table ]
            );
            while ( $row = $res->fetch_row() ) {
                $id = (int) array_shift( $row );
                if ( isset( $this->stored[ $id ] ) ) {
                    $this->stored[ $id ]['children'][ $table ][] = array_map( [ __CLASS__, 'norm' ], $row );
                }
            }
        }
    }

    private function index( int $id, $doi, $url ): void {
        if ( $doi !== null && trim( (string) $doi ) !== '' ) {
            $this->by_doi[ self::lower( trim( (string) $doi ) ) ] = $id;
        }
        if ( $url !== null && trim( (string) $url ) !== '' ) {
            $this->by_url[ self::lower( trim( (string) $url ) ) ] = $id;
        }
    }

    private function find( $doi, $url ) {
        if ( $doi !== null && isset( $this->by_doi[ self::lower( $doi ) ] ) ) {
            return $this->by_doi[ self::lower( $doi ) ];
        }
        if ( $url !== null && isset( $this->by_url[ self::lower( $url ) ] ) ) {
            return $this->by_url[ self::lower( $url ) ];
        }
        return null;
    }

    /** Write one entry (publication row and child rows) inside a transaction. */
    private function write( $id, array $rows ): int {
        $this->c->begin_transaction();
        try {
            $fields = $rows['row'];
            $fields['imported_at'] = gmdate( 'Y-m-d H:i:s' );
            $pub = $this->db->table( 'publications' );
            if ( $id ) {
                $set = implode( ', ', array_map( function ( $k ) { return "`$k` = ?"; }, array_keys( $fields ) ) );
                $this->run( "UPDATE $pub SET $set WHERE id = ?", array_merge( array_values( $fields ), [ (string) $id ] ) );
            } else {
                $cols  = '`' . implode( '`, `', array_keys( $fields ) ) . '`';
                $marks = implode( ', ', array_fill( 0, count( $fields ), '?' ) );
                $stmt  = $this->run( "INSERT INTO $pub ($cols) VALUES ($marks)", array_values( $fields ) );
                $id    = (int) $stmt->insert_id;
            }
            foreach ( self::CHILD_COLUMNS as $table => $cols ) {
                $t = $this->db->table( $table );
                $this->run( "DELETE FROM $t WHERE publication_id = ?", [ (string) $id ] );
                $sql = "INSERT INTO $t (publication_id, `" . implode( '`, `', $cols ) . '`) VALUES ('
                    . implode( ', ', array_fill( 0, count( $cols ) + 1, '?' ) ) . ')';
                foreach ( $rows['children'][ $table ] as $child ) {
                    $this->run( $sql, array_merge( [ (string) $id ], $child ) );
                }
            }
            $this->c->commit();
        } catch ( Throwable $e ) {
            $this->c->rollback();
            throw $e;
        }
        return $id;
    }

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Import entries and, when asked, prune the publications not among them.
     *
     * @param array $entries Entries of the intermediate JSON.
     * @param array $opt     dry_run (bool), prune (bool), prune_max (float, percent), force (bool).
     * @return array Report: exit_code, counts, inserted, updated, errors, prune.
     */
    public function import( array $entries, array $opt ): array {
        return $this->guarded( function () use ( $entries, $opt ) {
            return $this->do_import( $entries, $opt );
        } );
    }

    /**
     * Prune only: delete the publications that share no DOI or URL with the given entries
     * (each needs only `doi` and/or `url`). For an import sent in several parts: send the
     * parts to import() without prune, then all the identifiers here.
     */
    public function prune_only( array $entries, array $opt ): array {
        return $this->guarded( function () use ( $entries, $opt ) {
            $report = $this->new_report( $opt, count( $entries ) );
            $keep   = $this->keep_set( $entries );
            if ( ! $keep ) {
                $report['exit_code'] = 1;
                $report['message']   = 'No entry has a doi or url: pruning would empty the table. Nothing was done.';
                return $report;
            }
            $this->load_stored();
            $report['prune']     = $this->prune( $keep, $opt );
            $report['counts']['delete'] = $report['prune']['deleted'];
            $report['exit_code'] = $report['prune']['blocked'] ? 2 : 0;
            return $report;
        } );
    }

    /**
     * Run with mysqli errors as exceptions (WordPress turns them off globally) and a named
     * lock, so two imports never run at once on the same tables.
     */
    private function guarded( callable $fn ): array {
        $driver = new mysqli_driver();
        $old    = $driver->report_mode;
        mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
        $lock = 'yacadpush_import_' . md5( $this->db->prefix() );
        try {
            $res = $this->c->query( "SELECT GET_LOCK('" . $lock . "', 0)" );
            if ( (int) $res->fetch_row()[0] !== 1 ) {
                return [ 'exit_code' => 1, 'busy' => true, 'message' => 'Another import is running on these tables. Try again later.' ];
            }
            try {
                return $fn();
            } finally {
                $this->c->query( "SELECT RELEASE_LOCK('" . $lock . "')" );
            }
        } finally {
            foreach ( $this->stmts as $stmt ) {
                $stmt->close();
            }
            $this->stmts = [];
            mysqli_report( $old );
        }
    }

    private function new_report( array $opt, int $n ): array {
        return [
            'exit_code' => 0,
            'dry_run'   => ! empty( $opt['dry_run'] ),
            'counts'    => [ 'entries' => $n, 'insert' => 0, 'update' => 0, 'unchanged' => 0, 'error' => 0, 'delete' => 0 ],
            'inserted'  => [],
            'updated'   => [],
            'errors'    => [],
            'prune'     => null,
        ];
    }

    private function keep_set( array $entries ): array {
        $keep = [];
        foreach ( $entries as $e ) {
            list( $doi, $url ) = self::ids( $e );
            foreach ( self::keys( $doi, $url ) as $k ) {
                $keep[ $k ] = true;
            }
        }
        return $keep;
    }

    private static function title_of( $entry ): string {
        $t = is_array( $entry ) && isset( $entry['zenodo_metadata']['title'] ) && is_scalar( $entry['zenodo_metadata']['title'] )
            ? (string) $entry['zenodo_metadata']['title'] : '';
        return self::cut( $t, 120 );
    }

    private function do_import( array $entries, array $opt ): array {
        $dry    = ! empty( $opt['dry_run'] );
        $report = $this->new_report( $opt, count( $entries ) );
        $keep   = $this->keep_set( $entries );
        if ( ! empty( $opt['prune'] ) && ! $keep ) {
            $report['exit_code'] = 1;
            $report['message']   = 'No entry has a doi or url: pruning would empty the table. Nothing was done.';
            return $report;
        }

        $this->load_stored();
        foreach ( array_values( $entries ) as $i => $entry ) {
            list( $doi, $url ) = self::ids( $entry );
            $label = $doi !== null ? $doi : ( $url !== null ? $url : '?' );
            try {
                if ( ! is_array( $entry ) ) {
                    throw new InvalidArgumentException( 'entry is not an object' );
                }
                if ( $doi === null && $url === null ) {
                    throw new InvalidArgumentException( 'entry has neither doi nor url' );
                }
                $rows = $this->rows_for( $entry, $doi, $url );
                $id   = $this->find( $doi, $url );
                if ( $id && $this->stored[ $id ]['row'] === $rows['row'] && $this->stored[ $id ]['children'] === $rows['children'] ) {
                    $report['counts']['unchanged']++;
                    continue;
                }
                $kind = $id ? 'update' : 'insert';
                if ( ! $dry ) {
                    $old = $id ? $this->stored[ $id ]['row'] : null;
                    $id  = $this->write( $id, $rows );
                    if ( $old ) {
                        // The identifiers may have changed (a DOI found later): re-index.
                        unset( $this->by_doi[ self::lower( (string) $old['doi'] ) ], $this->by_url[ self::lower( (string) $old['url'] ) ] );
                    }
                    $this->stored[ $id ] = $rows;
                    $this->index( $id, $doi, $url );
                }
                $report['counts'][ $kind ]++;
                $report[ $kind === 'update' ? 'updated' : 'inserted' ][] = [ 'id' => $label, 'title' => self::title_of( $entry ) ];
            } catch ( Throwable $e ) {
                $report['counts']['error']++;
                $report['errors'][] = [ 'index' => $i, 'id' => $label, 'message' => $e->getMessage() ];
            }
        }

        if ( ! empty( $opt['prune'] ) ) {
            $report['prune'] = $this->prune( $keep, $opt );
            $report['counts']['delete'] = $report['prune']['deleted'];
        }
        $report['exit_code'] = $report['counts']['error'] ? 1 : ( ! empty( $report['prune']['blocked'] ) ? 2 : 0 );
        return $report;
    }

    /**
     * Delete the publications sharing no key with $keep, unless that is more than
     * prune_max percent of the table and force is not set.
     */
    private function prune( array $keep, array $opt ): array {
        $dry   = ! empty( $opt['dry_run'] );
        $max   = isset( $opt['prune_max'] ) ? (float) $opt['prune_max'] : 10.0;
        $force = ! empty( $opt['force'] );
        $gone  = [];
        foreach ( $this->stored as $id => $data ) {
            $match = false;
            foreach ( self::keys( $data['row']['doi'] !== null ? trim( $data['row']['doi'] ) : null, $data['row']['url'] !== null ? trim( $data['row']['url'] ) : null ) as $k ) {
                if ( isset( $keep[ $k ] ) ) {
                    $match = true;
                    break;
                }
            }
            if ( ! $match ) {
                $label  = $data['row']['doi'] !== null && $data['row']['doi'] !== '' ? $data['row']['doi'] : ( $data['row']['url'] !== null ? $data['row']['url'] : '?' );
                $gone[ $id ] = [ 'id' => $label, 'title' => self::cut( (string) $data['row']['title'], 120 ) ];
            }
        }
        $total = count( $this->stored );
        $pct   = $total ? round( 100.0 * count( $gone ) / $total, 1 ) : 0.0;
        $out   = [
            'candidates'  => count( $gone ),
            'total'       => $total,
            'percent'     => $pct,
            'max_percent' => $max,
            'force'       => $force,
            'blocked'     => false,
            'deleted'     => 0,
            'items'       => array_values( $gone ),
        ];
        if ( ! $gone ) {
            return $out;
        }
        if ( $total && 100.0 * count( $gone ) / $total > $max && ! $force ) {
            $out['blocked'] = true;
            $out['message'] = sprintf(
                'Safety stop: this would delete %.1f%% of the publications (limit %g%%). Nothing was deleted. Check the entries; to delete anyway, send force=true (or raise prune_max).',
                $pct, $max
            );
            return $out;
        }
        if ( $dry ) {
            return $out;
        }
        $ids = array_keys( $gone );
        $this->c->begin_transaction();
        try {
            foreach ( array_chunk( $ids, 500 ) as $chunk ) {
                $marks = implode( ',', array_fill( 0, count( $chunk ), '?' ) );
                $chunk = array_map( 'strval', $chunk );
                foreach ( self::CHILD_TABLES as $table ) {
                    $this->run( 'DELETE FROM ' . $this->db->table( $table ) . " WHERE publication_id IN ($marks)", $chunk );
                }
                $this->run( 'DELETE FROM ' . $this->db->table( 'publications' ) . " WHERE id IN ($marks)", $chunk );
            }
            $this->c->commit();
        } catch ( Throwable $e ) {
            $this->c->rollback();
            throw $e;
        }
        foreach ( $ids as $id ) {
            unset( $this->stored[ $id ] );
        }
        $out['deleted'] = count( $ids );
        return $out;
    }
}
