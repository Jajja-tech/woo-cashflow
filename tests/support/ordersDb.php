<?php
/**
 * The order tables on a real SQL engine (SQLite in memory), so the statements
 * that CashFlow_Orders builds are executed and not only compared as text.
 * Both homes of an order are there: wp_posts, and WooCommerce's own table.
 */
class CF_Orders_WPDB {
    public string $prefix = 'wp_';
    public string $posts  = 'wp_posts';
    public string $last_error = '';
    public ?string $fail = null;     // set: the next statements fail like MySQL
    private PDO $db;

    public function __construct() {
        $this->db = new PDO( 'sqlite::memory:' );
        $this->db->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
        $this->db->exec( 'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_date_gmt TEXT);
            CREATE TABLE wp_wc_orders (id INTEGER PRIMARY KEY, type TEXT, status TEXT, date_created_gmt TEXT)' );
    }
    public function add( int $id, string $status = 'wc-processing', ?string $date = '2026-12-20 10:00:00', string $type = 'shop_order' ): void {
        foreach ( [ 'wp_posts', 'wp_wc_orders' ] as $t ) {
            $this->db->prepare( "INSERT INTO $t VALUES (?, ?, ?, ?)" )->execute( [ $id, $type, $status, $date ] );
        }
    }
    public function clear( string $table ): void { $this->db->exec( "DELETE FROM $table" ); }

    public function prepare( $sql, ...$args ) {
        $args = count( $args ) === 1 && is_array( $args[0] ) ? $args[0] : $args;
        return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$args ) {
            if ( ! $args ) { throw new RuntimeException( 'harness: fewer values than places' ); }
            $v = array_shift( $args );
            return '%d' === $m[0] ? (string) (int) $v : $this->db->quote( (string) $v );
        }, $sql );
    }
    private function run( string $sql ): array {
        $this->last_error = '';
        if ( null !== $this->fail ) { $this->last_error = $this->fail; return []; }
        return $this->db->query( $sql )->fetchAll( PDO::FETCH_COLUMN );
    }
    public function get_col( $sql ) { return $this->run( $sql ); }
    public function get_var( $sql ) { return $this->run( $sql )[0] ?? null; }
}
