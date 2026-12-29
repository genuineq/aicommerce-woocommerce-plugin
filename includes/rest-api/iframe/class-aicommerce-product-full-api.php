<?php
/**
 * Product Full API Endpoint
 *
 * Returns complete product data: all auto-discovered taxonomies, all attributes
 * (global and local), full gallery, variations, downloads, and custom meta.
 *
 * @package AICommerce
 */

namespace AICommerce;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * ProductFullAPI Class
 */
class ProductFullAPI {
    /** Product API cache schema version. */
    private const CACHE_VERSION = 'v4';
    private const VARIATION_REVISION_OPTION = 'aicommerce_variation_export_revision';
    private $preview_variation_ids = array();


    /**
     * Constructor
     */
    public function __construct() {
        /** Register the full product endpoints used by the iframe when it needs complete product context. */
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );

        /** Invalidate list and single-product caches whenever products are modified. */
        add_action( 'save_post_product', array( $this, 'clear_products_cache' ) );
        add_action( 'save_post_product', array( $this, 'clear_single_product_cache' ) );
        add_action( 'woocommerce_update_product', array( $this, 'clear_products_cache' ) );
        add_action( 'woocommerce_update_product', array( $this, 'clear_single_product_cache' ) );
        add_action( 'woocommerce_product_set_stock', array( $this, 'clear_products_cache' ) );
        add_action( 'woocommerce_product_set_stock', array( $this, 'clear_stock_product_cache' ) );
        add_action( 'woocommerce_variation_set_stock', array( $this, 'clear_products_cache' ) );
        add_action( 'woocommerce_variation_set_stock', array( $this, 'clear_stock_product_cache' ) );
        add_action( 'woocommerce_product_set_stock_status', array( $this, 'clear_products_cache' ) );
        add_action( 'woocommerce_product_set_stock_status', array( $this, 'clear_stock_status_product_cache' ), 10, 3 );
        add_action( 'woocommerce_variation_set_stock_status', array( $this, 'clear_products_cache' ) );
        add_action( 'woocommerce_variation_set_stock_status', array( $this, 'clear_stock_status_product_cache' ), 10, 3 );

        // A catalog-wide revision lets a paginated reader detect concurrent edits.
        add_action( 'save_post_product', array( $this, 'mark_variation_export_changed' ) );
        add_action( 'save_post_product_variation', array( $this, 'mark_variation_export_changed' ) );
        add_action( 'before_delete_post', array( $this, 'mark_variation_export_changed' ) );
        add_action( 'save_post_product_variation', array( $this, 'clear_variation_parent_cache' ) );
        add_action( 'before_delete_post', array( $this, 'clear_variation_parent_cache' ) );
        add_action( 'added_post_meta', array( $this, 'mark_variation_meta_changed' ), 10, 2 );
        add_action( 'updated_post_meta', array( $this, 'mark_variation_meta_changed' ), 10, 2 );
        add_action( 'deleted_post_meta', array( $this, 'mark_variation_meta_changed' ), 10, 2 );
        // WooCommerce can update stock directly in SQL, bypassing post-meta hooks.
        add_action( 'woocommerce_product_set_stock', array( $this, 'mark_variation_stock_changed' ) );
        add_action( 'woocommerce_variation_set_stock', array( $this, 'mark_variation_stock_changed' ) );
        add_action( 'woocommerce_product_set_stock_status', array( $this, 'mark_variation_export_changed' ) );
        add_action( 'woocommerce_variation_set_stock_status', array( $this, 'mark_variation_export_changed' ) );
    }

    /**
     * Register REST API routes
     */
    public function register_routes(): void {
        /** Keep all full-data product routes under the plugin REST namespace. */
        $namespace = 'aicommerce/v1';

        /** Register the single-product endpoint used when the iframe needs one complete product payload. */
        register_rest_route(
            $namespace,
            '/products/(?P<id>\d+)',
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_product' ),
                'permission_callback' => '__return_true',
                'args'                => array(
                    'id' => array(
                        'description' => __( 'Product ID', 'aicommerce' ),
                        'type'        => 'integer',
                        'minimum'     => 1,
                        'required'    => true,
                    ),
                ),
            )
        );

        register_rest_route(
            $namespace,
            '/products/(?P<id>\d+)/variations',
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_product_variations' ),
                'permission_callback' => '__return_true',
                'args'                => array(
                    'id'       => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ),
                    'limit'    => array( 'type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 100 ),
                    'cursor'   => array( 'type' => 'integer', 'default' => 0, 'minimum' => 0 ),
                    'revision' => array( 'type' => 'string', 'default' => '', 'maxLength' => 64 ),
                ),
            )
        );

        /** Register the paginated full-product listing endpoint for catalog browsing. */
        register_rest_route(
            $namespace,
            '/products',
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_products' ),
                'permission_callback' => '__return_true',
                'args'                => array(
                    'per_page' => array(
                        'description' => __( 'Number of products per page', 'aicommerce' ),
                        'type'        => 'integer',
                        'default'     => 20,
                        'minimum'     => 1,
                        'maximum'     => 100,
                    ),
                    'page'     => array(
                        'description' => __( 'Page number', 'aicommerce' ),
                        'type'        => 'integer',
                        'default'     => 1,
                        'minimum'     => 1,
                    ),
                    'orderby'  => array(
                        'description' => __( 'Sort field', 'aicommerce' ),
                        'type'        => 'string',
                        'default'     => 'date',
                        'enum'        => array( 'id', 'date', 'title', 'price', 'popularity', 'rating', 'menu_order' ),
                    ),
                    'order'    => array(
                        'description' => __( 'Sort direction', 'aicommerce' ),
                        'type'        => 'string',
                        'default'     => 'DESC',
                        'enum'        => array( 'ASC', 'DESC' ),
                    ),
                ),
            )
        );
    }

    /**
     * GET /aicommerce/v1/products/{id}
     */
    public function get_product( \WP_REST_Request $request ): \WP_REST_Response {
        /** Validate the iframe request before exposing product data. */
        $validation = APIValidator::validate_request( $request );
        if ( ! $validation['valid'] ) {
            return APIValidator::error_response( $validation );
        }

        /** Normalize the requested product ID. */
        $requested_id = absint( $request->get_param( 'id' ) );
        $product_id   = $requested_id;
        $variation_id = 0;

        /** Cache complete single-product payloads because they are relatively expensive to assemble. */
        $cache_key = 'aic_p_' . self::CACHE_VERSION . '_single_instock_' . $requested_id;
        $cached    = get_transient( $cache_key );
        if ( false !== $cached ) {
            return new \WP_REST_Response( $cached, 200 );
        }

        /** Load the WooCommerce product object for existence and status checks. */
        $product = wc_get_product( $requested_id );

        /** Variation IDs resolve to their parent product while preserving the requested variation. */
        if ( $product && $product->is_type( 'variation' ) ) {
            $variation_id = $product->get_id();
            $product_id   = $product->get_parent_id();
            $product      = $product_id > 0 ? wc_get_product( $product_id ) : false;
        }

        /** Reject missing products or non-product post types with a stable not-found payload. */
        if ( ! $product || 'product' !== get_post_type( $product_id ) ) {
            return new \WP_REST_Response(
                array(
                    'success' => false,
                    'code'    => 'product_not_found',
                    'message' => __( 'Product not found.', 'aicommerce' ),
                ),
                404
            );
        }

        /** Hide unpublished products from the iframe API. */
        if ( 'publish' !== $product->get_status() ) {
            return new \WP_REST_Response(
                array(
                    'success' => false,
                    'code'    => 'product_not_published',
                    'message' => __( 'Product is not published.', 'aicommerce' ),
                ),
                404
            );
        }

        /** Hide unavailable products from indexing and catalog consumers. */
        if ( ! $product->is_in_stock() ) {
            return new \WP_REST_Response(
                array(
                    'success' => false,
                    'code'    => 'product_out_of_stock',
                    'message' => __( 'Product is out of stock.', 'aicommerce' ),
                ),
                404
            );
        }

        /** Build the full product payload using the same batch formatter used by paginated listing. */
        $forced_variations = $variation_id > 0
            ? array( $product_id => array( $variation_id ) )
            : array();
        $products_data = $this->format_products_batch( array( $product_id ), $forced_variations );

        /** Defend against formatter edge cases by returning not found if no payload was produced. */
        if ( empty( $products_data ) ) {
            return new \WP_REST_Response(
                array(
                    'success' => false,
                    'code'    => 'product_not_found',
                    'message' => __( 'Product not found.', 'aicommerce' ),
                ),
                404
            );
        }

        /** Wrap the full product in a stable success envelope expected by iframe consumers. */
        $data = array(
            'success'                => true,
            'product'                => $products_data[0],
            'requested_id'           => $requested_id,
            'requested_variation_id' => $variation_id ?: null,
        );

        /** Cache the final single-product response for short repeated lookups. */
        set_transient( $cache_key, $data, 5 * MINUTE_IN_SECONDS );
        return new \WP_REST_Response( $data, 200 );
    }

    /** Return a bounded page of variation candidates, ordered by ID. */
    public function get_product_variations( \WP_REST_Request $request ): \WP_REST_Response {
        $validation = APIValidator::validate_request( $request );
        if ( ! $validation['valid'] ) {
            return APIValidator::error_response( $validation );
        }

        $product_id = absint( $request->get_param( 'id' ) );
        $limit      = min( 100, max( 1, absint( $request->get_param( 'limit' ) ) ?: 50 ) );
        $cursor     = absint( $request->get_param( 'cursor' ) );
        $requested_revision = (string) $request->get_param( 'revision' );
        $revision = $this->get_variation_export_revision();
        if ( null === $revision ) {
            return new \WP_REST_Response( array( 'success' => false, 'code' => 'variation_export_failed', 'message' => __( 'Could not read the catalog revision.', 'aicommerce' ) ), 500 );
        }
        if ( ( $cursor > 0 && '' === $requested_revision ) || ( '' !== $requested_revision && $requested_revision !== $revision ) ) {
            return $this->variation_export_changed_response();
        }

        $product = wc_get_product( $product_id );
        if ( ! $product || ! $product->is_type( 'variable' ) || 'publish' !== $product->get_status() ) {
            return new \WP_REST_Response( array( 'success' => false, 'code' => 'variable_product_not_found', 'message' => __( 'Published variable product not found.', 'aicommerce' ) ), 404 );
        }
        if ( ! $product->is_in_stock() ) {
            return new \WP_REST_Response( array( 'success' => false, 'code' => 'product_out_of_stock', 'message' => __( 'Product is out of stock.', 'aicommerce' ) ), 404 );
        }

        global $wpdb;
        // Keyset pagination avoids loading all child IDs or drifting offsets.
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_parent = %d AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
            $product_id,
            $cursor,
            $limit + 1
        ) );
        if ( '' !== $wpdb->last_error ) {
            return new \WP_REST_Response( array( 'success' => false, 'code' => 'variation_export_failed', 'message' => __( 'Could not load product variations.', 'aicommerce' ) ), 500 );
        }
        $has_more = count( $ids ) > $limit;
        $ids      = array_map( 'intval', array_slice( $ids, 0, $limit ) );
        if ( $ids ) {
            _prime_post_caches( $ids, false, true );
        }
        $variations = array();
        foreach ( $ids as $variation_id ) {
            $variation = $this->format_variation( $product, $variation_id );
            if ( null !== $variation ) {
                $variations[] = $variation;
            }
        }

        if ( $revision !== $this->get_variation_export_revision() ) {
            return $this->variation_export_changed_response();
        }

        return new \WP_REST_Response( array(
            'success'             => true,
            'product_id'          => $product_id,
            'variations'          => $variations,
            'variations_complete' => ! $has_more,
            'next_cursor'         => $has_more ? end( $ids ) : null,
            'revision'            => $revision,
        ), 200 );
    }

    /**
     * GET /aicommerce/v1/products
     */
    public function get_products( \WP_REST_Request $request ): \WP_REST_Response {
        /** Validate the signed request before reading product catalog data. */
        $validation = APIValidator::validate_request( $request );
        if ( ! $validation['valid'] ) {
            return APIValidator::error_response( $validation );
        }

        /** Normalize pagination and sort inputs. */
        $per_page = absint( $request->get_param( 'per_page' ) ) ?: 20;
        $page     = absint( $request->get_param( 'page' ) ) ?: 1;
        $orderby  = sanitize_text_field( (string) $request->get_param( 'orderby' ) );
        $order    = strtoupper( sanitize_text_field( (string) $request->get_param( 'order' ) ) );

        /** Cache full listing pages because their formatting cost is materially higher than lightweight search. */
        $cache_key = 'aic_p_' . self::CACHE_VERSION . '_instock_' . md5( $page . '|' . $per_page . '|' . $orderby . '|' . $order );
        $cached    = get_transient( $cache_key );
        if ( false !== $cached ) {
            return new \WP_REST_Response( $cached, 200 );
        }

        /** Query the current page of product IDs plus the total catalog count for the chosen ordering. */
        list( $ids, $total ) = $this->query_products( $per_page, $page, $orderby, $order );

        /** Format the page of products into the iframe-facing response shape. */
        $products = $this->format_products_batch( $ids );
        $pages    = $per_page > 0 ? (int) ceil( $total / $per_page ) : 0;

        $data = array(
            'success'      => true,
            'products'     => $products,
            'total'        => $total,
            'per_page'     => $per_page,
            'current_page' => $page,
            'pages'        => $pages,
        );

        /** Cache the assembled listing response for reuse by repeated iframe paging. */
        set_transient( $cache_key, $data, 30 * MINUTE_IN_SECONDS );
        return new \WP_REST_Response( $data, 200 );
    }

    /**
     * Query published products, return [ $ids[], $total ].
     *
     * Supported $orderby values are mapped to WP_Query equivalents.
     * Meta-based sorts (price, popularity, rating) add a single meta_key join.
     */
    private function query_products( int $per_page, int $page, string $orderby, string $order ): array {
        /** Map supported public order keys to the WooCommerce meta keys required by WP_Query. */
        $meta_orderby_map = array(
            'price'      => '_price',
            'popularity' => 'total_sales',
            'rating'     => '_wc_average_rating',
        );

        /** Start from a paginated published-products query. */
        $query_args = array(
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'fields'         => 'ids',
            'order'          => in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'DESC',
            'meta_query'     => array(
                array(
                    'key'   => '_stock_status',
                    'value' => 'instock',
                ),
            ),
        );

        /** Switch to numeric meta sorting for price, popularity, and rating. */
        if ( isset( $meta_orderby_map[ $orderby ] ) ) {
            $query_args['orderby']  = 'meta_value_num';
            $query_args['meta_key'] = $meta_orderby_map[ $orderby ];
        } else {
            /** Fall back to a safe native post sort when the requested order key is unsupported. */
            $query_args['orderby'] = 'id' === $orderby
                ? 'ID'
                : ( in_array( $orderby, array( 'title', 'menu_order', 'date' ), true )
                    ? $orderby
                    : 'date' );
        }

        /** Execute the paginated product query. */
        $query = new \WP_Query( $query_args );

        /** Return the product IDs plus the total match count for pagination metadata. */
        return array( (array) $query->posts, (int) $query->found_posts );
    }

    /**
     * Batch-format products with full data.
     *
     * Query budget per call:
     *   2   — _prime_post_caches( $product_ids )   posts + postmeta
     *   N   — wp_get_object_terms per taxonomy      (auto-discovered, 1 query each)
     *   2   — _prime_post_caches( $variation_ids )  variation posts + postmeta
     *   1   — update_meta_cache( $image_ids )       attachment alt text
     *   ─────────────────────────────────────────────────────────────────
     *   ~5 + number_of_taxonomies  (typically 8–12 total)
     */
    private function format_products_batch( array $product_ids, array $forced_variation_ids = array() ): array {
        if ( empty( $product_ids ) ) {
            return array();
        }

        // 1. Load all product posts + postmeta into WP object cache (2 queries).
        //    After this, every wc_get_product() call reads from memory — 0 DB queries.
        _prime_post_caches( $product_ids, false, true );

        // 2. Auto-discover every taxonomy registered for the 'product' post type.
        //    This automatically picks up: product_cat, product_tag, product_type,
        //    product_visibility, product_shipping_class, pa_* (global attributes),
        //    custom-specifications, and any taxonomy added by third-party plugins.
        $taxonomies = get_object_taxonomies( 'product' );

        // 3. Batch-load terms for every taxonomy — 1 query per taxonomy.
        //    terms_map[taxonomy][product_id] = [ term_data, ... ]
        $terms_map = array();
        foreach ( $taxonomies as $taxonomy ) {
            $terms = wp_get_object_terms(
                $product_ids,
                $taxonomy,
                array( 'fields' => 'all_with_object_id' )
            );
            if ( is_wp_error( $terms ) ) {
                continue;
            }
            foreach ( $terms as $term ) {
                $terms_map[ $taxonomy ][ $term->object_id ][] = array(
                    'id'          => (int) $term->term_id,
                    'name'        => $term->name,
                    'slug'        => $term->slug,
                    'description' => $term->description,
                    'parent'      => (int) $term->parent,
                );
            }
        }

        // 4. First pass: load WC objects from cache and collect
        //    variation IDs + all image IDs for the next batch primes.
        $wc_products       = array();
        $all_variation_ids = array();
        $all_image_ids     = array();

        foreach ( $product_ids as $product_id ) {
            $product = wc_get_product( $product_id ); // reads from WP cache — 0 DB queries
            if ( ! $product || ! $product->is_in_stock() ) {
                continue;
            }

            $wc_products[ $product_id ] = $product;

            if ( $product->is_type( 'variable' ) ) {
                $var_ids = $this->get_preview_variation_ids( (int) $product_id );
                if ( ! empty( $forced_variation_ids[ $product_id ] ) && is_array( $forced_variation_ids[ $product_id ] ) ) {
                    $var_ids = array_values(
                        array_unique(
                            array_merge(
                                $var_ids,
                                array_map( 'absint', $forced_variation_ids[ $product_id ] )
                            )
                        )
                    );
                }
                $all_variation_ids = array_merge( $all_variation_ids, $var_ids );
            }

            // Collect main image + gallery images
            $image_id = $product->get_image_id();
            if ( $image_id ) {
                $all_image_ids[] = (int) $image_id;
            }
            foreach ( $product->get_gallery_image_ids() as $gid ) {
                $all_image_ids[] = (int) $gid;
            }
        }

        // 5. Prime variation posts + postmeta in 2 queries total.
        if ( ! empty( $all_variation_ids ) ) {
            _prime_post_caches( $all_variation_ids, false, true );
        }

        // 6. Prime image attachment meta (for alt text) in 1 query.
        if ( ! empty( $all_image_ids ) ) {
            update_meta_cache( 'post', array_unique( $all_image_ids ) );
        }

        // 7. Second pass: format each product — all data is in WP object cache.
        $products = array();
        foreach ( $product_ids as $product_id ) {
            if ( ! isset( $wc_products[ $product_id ] ) ) {
                continue;
            }
            $products[] = $this->format_product_full(
                $wc_products[ $product_id ],
                $terms_map,
                $taxonomies,
                isset( $forced_variation_ids[ $product_id ] ) && is_array( $forced_variation_ids[ $product_id ] )
                    ? $forced_variation_ids[ $product_id ]
                    : array()
            );
        }

        return $products;
    }

    /**
     * Build a complete product data array.
     *
     * All taxonomy terms come from the pre-loaded $terms_map — no extra queries.
     * All attachment meta (alt text) was primed — wp_get_attachment_image_url reads cache.
     *
     * @param \WC_Product $product    The WooCommerce product object.
     * @param array       $terms_map  [taxonomy => [product_id => [term_data]]]
     * @param array       $taxonomies All registered product taxonomies.
     */
    private function format_product_full( \WC_Product $product, array $terms_map, array $taxonomies, array $forced_variation_ids = array() ): array {
        $product_id = $product->get_id();

        // ── Images ───────────────────────────────────────────────────────────
        $main_image_id = $product->get_image_id();
        $gallery_ids   = $product->get_gallery_image_ids();
        $images        = array();

        foreach ( array_merge( array( $main_image_id ), $gallery_ids ) as $image_id ) {
            if ( ! $image_id ) {
                continue;
            }
            $images[] = array(
                'id'       => (int) $image_id,
                'url'      => wp_get_attachment_image_url( $image_id, 'full' ) ?: '',
                'thumb'    => wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) ?: '',
                'alt'      => get_post_meta( $image_id, '_wp_attachment_image_alt', true ) ?: '',
                'title'    => get_the_title( $image_id ) ?: '',
                'featured' => ( (int) $image_id === (int) $main_image_id ),
            );
        }

        // ── Taxonomies (auto-discovered) ─────────────────────────────────────
        // Every taxonomy registered for 'product' is included automatically.
        // terms_map already has all data — zero extra queries here.
        $taxonomy_data = array();
        foreach ( $taxonomies as $taxonomy ) {
            $tax_object = get_taxonomy( $taxonomy );
            $taxonomy_data[ $taxonomy ] = array(
                'label' => $tax_object ? $tax_object->label : $taxonomy,
                'terms' => $terms_map[ $taxonomy ][ $product_id ] ?? array(),
            );
        }

        // ── WooCommerce Attributes ────────────────────────────────────────────
        // Global attributes (pa_*) reuse data already in terms_map.
        // Local attributes read options from postmeta (already in WP cache).
        $attributes_data = array();
        foreach ( $product->get_attributes() as $attribute ) {
            if ( $attribute->is_taxonomy() ) {
                $attr_terms = $terms_map[ $attribute->get_name() ][ $product_id ] ?? array();
                $attributes_data[] = array(
                    'id'           => $attribute->get_id(),
                    'name'         => $attribute->get_name(),
                    'label'        => wc_attribute_label( $attribute->get_name() ),
                    'type'         => 'global',
                    'is_visible'   => (bool) $attribute->get_visible(),
                    'is_variation' => (bool) $attribute->get_variation(),
                    'options'      => $attr_terms,
                );
            } else {
                $options = array_map(
                    function ( $option ) {
                        return array(
                            'name' => $option,
                            'slug' => sanitize_title( $option ),
                        );
                    },
                    $attribute->get_options()
                );
                $attributes_data[] = array(
                    'id'           => 0,
                    'name'         => $attribute->get_name(),
                    'label'        => $attribute->get_name(),
                    'type'         => 'local',
                    'is_visible'   => (bool) $attribute->get_visible(),
                    'is_variation' => (bool) $attribute->get_variation(),
                    'options'      => $options,
                );
            }
        }

        // ── Variations (variable products only) ───────────────────────────────
        $variations_data = array();
        if ( $product->is_type( 'variable' ) ) {
            $variation_ids = $this->get_preview_variation_ids( (int) $product_id );
            if ( ! empty( $forced_variation_ids ) ) {
                $variation_ids = array_values(
                    array_unique(
                        array_merge(
                            $variation_ids,
                            array_map( 'absint', $forced_variation_ids )
                        )
                    )
                );
            }

            foreach ( $variation_ids as $variation_id ) {
                $variation_data = $this->format_variation( $product, (int) $variation_id );
                if ( null !== $variation_data ) {
                    $variations_data[] = $variation_data;
                }
            }
        }

        // ── Downloads ────────────────────────────────────────────────────────
        $downloads_data = array();
        if ( $product->is_downloadable() ) {
            foreach ( $product->get_downloads() as $download ) {
                $downloads_data[] = array(
                    'id'   => $download->get_id(),
                    'name' => $download->get_name(),
                );
            }
        }

        // ── Public product meta useful for catalog/search context ─────────────
        $meta_data = array();
        foreach ( $product->get_meta_data() as $meta ) {
            $entry = $meta->get_data();

            if ( isset( $entry['key'] ) && $this->is_allowed_product_meta_key( (string) $entry['key'] ) ) {
                $value = $this->normalize_product_meta_value( $entry['value'] ?? '' );

                $meta_data[] = array(
                    'key'   => $entry['key'],
                    'value' => $value,
                );
            }
        }

        // ── Date helpers ─────────────────────────────────────────────────────
        $date_created  = $product->get_date_created();
        $date_modified = $product->get_date_modified();
        $sale_from     = $product->get_date_on_sale_from();
        $sale_to       = $product->get_date_on_sale_to();

        return array(
            // Identity
            'id'                 => $product_id,
            'name'               => $product->get_name(),
            'slug'               => $product->get_slug(),
            'permalink'          => $product->get_permalink(),
            'date_created'       => $date_created  ? $date_created->date( 'c' )  : null,
            'date_modified'      => $date_modified ? $date_modified->date( 'c' ) : null,
            'menu_order'         => $product->get_menu_order(),
            'parent_id'          => $product->get_parent_id(),

            // Type & status
            'type'               => $product->get_type(),
            'status'             => $product->get_status(),
            'featured'           => $product->is_featured(),
            'virtual'            => $product->is_virtual(),
            'downloadable'       => $product->is_downloadable(),

            // Description
            'description'        => $product->get_description(),
            'short_description'  => $product->get_short_description(),

            // Pricing
            'sku'                => $product->get_sku(),
            // Store currency is shared by the catalog and applies to every price above.
            'currency'           => get_woocommerce_currency(),
            'price'              => $product->get_price(),
            'regular_price'      => $product->get_regular_price(),
            'sale_price'         => $product->get_sale_price(),
            'on_sale'            => $product->is_on_sale(),
            'date_on_sale_from'  => $sale_from ? $sale_from->date( 'c' ) : null,
            'date_on_sale_to'    => $sale_to   ? $sale_to->date( 'c' )   : null,

            // Stock
            'stock_status'       => $product->get_stock_status(),
            'stock_quantity'     => $product->get_stock_quantity(),
            'manage_stock'       => $product->get_manage_stock(),
            'backorders'         => $product->get_backorders(),
            'backorders_allowed' => $product->backorders_allowed(),
            'sold_individually'  => $product->is_sold_individually(),
            'availability'       => ProductAvailability::build_availability_payload( $product ),

            // Physical
            'weight'             => $product->get_weight(),
            'dimensions'         => array(
                'length' => $product->get_length(),
                'width'  => $product->get_width(),
                'height' => $product->get_height(),
            ),

            // Shipping & tax
            'shipping_class'     => $product->get_shipping_class(),
            'shipping_class_id'  => $product->get_shipping_class_id(),
            'tax_status'         => $product->get_tax_status(),
            'tax_class'          => $product->get_tax_class(),

            // Reviews
            'average_rating'     => $product->get_average_rating(),
            'rating_count'       => $product->get_rating_count(),
            'review_count'       => $product->get_review_count(),

            // Relations
            'upsell_ids'         => $product->get_upsell_ids(),
            'cross_sell_ids'     => $product->get_cross_sell_ids(),

            // Downloads
            'downloads'          => $downloads_data,
            'download_limit'     => $product->get_download_limit(),
            'download_expiry'    => $product->get_download_expiry(),

            // Images (main + gallery)
            'images'             => $images,

            // WooCommerce attributes (global pa_* and local)
            'attributes'         => $attributes_data,

            // All taxonomies auto-discovered (product_cat, product_tag,
            // pa_*, custom-specifications, and any third-party taxonomies)
            'taxonomies'         => $taxonomy_data,

            // Variations (variable products, max 20)
            'variations'         => $variations_data,
            // This endpoint currently limits variable products to the first 20 children.
            'variations_complete' => ! $product->is_type( 'variable' ),

            // Public custom meta
            'meta_data'          => $meta_data,
        );
    }

    /**
     * Allow only product metadata that is useful for public catalog context.
     *
     * @param string $key Product meta key.
     * @return bool True when the meta key is safe to expose.
     */
    private function is_allowed_product_meta_key( string $key ): bool {
        $allowed_meta_keys = array(
            'brand',
            'manufacturer',
            'material',
            'color',
            'size',
            'condition',
            'gtin',
            'ean',
            'upc',
            'isbn',
            'mpn',
            'model',
            'part_number',
            'product_code',
            'specifications',
            'features',
        );

        /**
         * Let stores add explicitly public catalog fields without exposing every
         * non-underscored product meta key.
         */
        $allowed_meta_keys = apply_filters( 'aicommerce_allowed_product_meta_keys', $allowed_meta_keys );

        return in_array( sanitize_key( $key ), array_map( 'sanitize_key', (array) $allowed_meta_keys ), true );
    }

    /**
     * Normalize public product meta values before exposing them through the API.
     *
     * @param mixed $value Raw meta value.
     * @return mixed Normalized scalar value.
     */
    private function normalize_product_meta_value( $value ) {
        if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
            return $value;
        }

        if ( is_array( $value ) ) {
            $value = wp_json_encode( $value );
        }

        if ( is_object( $value ) ) {
            $value = method_exists( $value, '__toString' ) ? (string) $value : '';
        }

        $value = sanitize_textarea_field( (string) $value );

        return strlen( $value ) > 1000 ? substr( $value, 0, 1000 ) : $value;
    }

    /** Bound the legacy product preview without loading the complete child list. */
    private function get_preview_variation_ids( int $product_id ): array {
        if ( ! isset( $this->preview_variation_ids[ $product_id ] ) ) {
            $this->preview_variation_ids[ $product_id ] = array_map( 'intval', get_posts( array(
                'post_type'              => 'product_variation',
                'post_status'            => 'publish',
                'post_parent'            => $product_id,
                'posts_per_page'         => 20,
                'orderby'                => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
                'fields'                 => 'ids',
                'no_found_rows'          => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            ) ) );
        }
        return $this->preview_variation_ids[ $product_id ];
    }

    /** Format one published, purchasable, in-stock variation. */
    private function format_variation( \WC_Product $product, int $variation_id ): ?array {
        $variation = wc_get_product( $variation_id );
        if ( ! $variation || ! $variation->is_type( 'variation' ) || 'publish' !== $variation->get_status() || (int) $variation->get_parent_id() !== (int) $product->get_id() || ! $variation->is_purchasable() || ! $variation->is_in_stock() || 'instock' !== $variation->get_stock_status() ) {
            return null;
        }

        $var_attrs = array();
        foreach ( $variation->get_variation_attributes() as $key => $value ) {
            if ( '' !== $value ) {
                $var_attrs[ $key ] = $value;
            }
        }

        $var_image_id = $variation->get_image_id();
        return array(
            'variation_id'   => (int) $variation_id,
            'sku'            => $variation->get_sku(),
            'price'          => $variation->get_price(),
            'regular_price'  => $variation->get_regular_price(),
            'sale_price'     => $variation->get_sale_price(),
            'on_sale'        => $variation->is_on_sale(),
            'stock_status'   => $variation->get_stock_status(),
            'stock_quantity' => $variation->get_stock_quantity(),
            'manage_stock'   => $variation->get_manage_stock(),
            'availability'   => ProductAvailability::build_availability_payload( $product, $variation ),
            'weight'         => $variation->get_weight(),
            'dimensions'     => array(
                'length' => $variation->get_length(),
                'width'  => $variation->get_width(),
                'height' => $variation->get_height(),
            ),
            'image'          => array(
                'id'    => (int) $var_image_id,
                'url'   => $var_image_id
                    ? ( wp_get_attachment_image_url( $var_image_id, 'full' ) ?: '' )
                    : '',
                'thumb' => $var_image_id
                    ? ( wp_get_attachment_image_url( $var_image_id, 'woocommerce_thumbnail' ) ?: '' )
                    : '',
            ),
            'attributes'     => $var_attrs,
            'variation_data' => array_merge(
                array( 'variation_id' => (int) $variation_id ),
                $var_attrs
            ),
        );
    }

    /** Read the revision directly so persistent object caches cannot hide a change. */
    private function get_variation_export_revision(): ?string {
        global $wpdb;
        $revision = $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::VARIATION_REVISION_OPTION
        ) );
        if ( '' !== $wpdb->last_error ) {
            return null;
        }
        return null === $revision ? '0' : (string) $revision;
    }

    /** Advance the revision after ordinary WooCommerce product and variation writes. */
    public function mark_variation_export_changed( int $post_id ): void {
        if ( ! in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) ) {
            return;
        }
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            self::VARIATION_REVISION_OPTION,
            wp_generate_uuid4()
        ) );
    }

    /** Post metadata hooks pass the meta ID before the product ID. */
    public function mark_variation_meta_changed( $meta_id, int $post_id ): void {
        $this->mark_variation_export_changed( $post_id );
    }

    /** Stock changes may be persisted without the WordPress post-meta hooks. */
    public function mark_variation_stock_changed( \WC_Product $product ): void {
        $this->mark_variation_export_changed( (int) $product->get_id() );
    }

    /** Invalidate legacy parent previews when a child is saved or deleted. */
    public function clear_variation_parent_cache( int $post_id ): void {
        if ( 'product_variation' !== get_post_type( $post_id ) ) {
            return;
        }
        $parent_id = (int) wp_get_post_parent_id( $post_id );
        if ( $parent_id > 0 ) {
            unset( $this->preview_variation_ids[ $parent_id ] );
            $this->clear_single_product_cache( $parent_id );
            $this->clear_products_cache();
        }
    }

    private function variation_export_changed_response(): \WP_REST_Response {
        return new \WP_REST_Response( array(
            'success' => false,
            'code'    => 'variation_export_changed',
            'message' => __( 'Catalog changed during variation export; restart from the first page.', 'aicommerce' ),
        ), 409 );
    }

    /**
     * Invalidate single product cache when that product is saved.
     *
     * @param int $product_id
     */
    public function clear_single_product_cache( int $product_id ): void {
        delete_transient( 'aic_p_' . self::CACHE_VERSION . '_single_instock_' . $product_id );
        delete_transient( 'aic_p_single_instock_' . $product_id );
        delete_transient( 'aic_p_single_' . $product_id );
    }

    /**
     * Invalidate single-product cache when stock quantity changes.
     */
    public function clear_stock_product_cache( \WC_Product $product ): void {
        $product_id = $product->get_parent_id() ?: $product->get_id();
        if ( $product_id > 0 ) {
            $this->clear_single_product_cache( (int) $product_id );
        }
    }

    /**
     * Invalidate single-product cache when stock status changes.
     */
    public function clear_stock_status_product_cache( int $product_id, string $stock_status = '', ?\WC_Product $product = null ): void {
        if ( $product ) {
            $product_id = $product->get_parent_id() ?: $product->get_id();
        }

        if ( $product_id > 0 ) {
            $this->clear_single_product_cache( (int) $product_id );
        }
    }

    /**
     * Invalidate products list cache when any product is saved.
     */
    public function clear_products_cache( ...$args ): void {
        static $cleared = false;
        if ( $cleared ) {
            return;
        }
        $cleared = true;

        global $wpdb;
        $wpdb->query(
            "DELETE FROM {$wpdb->options}
            WHERE option_name LIKE '_transient_aic_p_%'
            OR option_name LIKE '_transient_timeout_aic_p_%'"
        );
    }
}
