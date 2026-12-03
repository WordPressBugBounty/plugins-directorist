<?php

namespace Directorist;

defined( "ABSPATH" ) || exit;

use Exception;
use WP_REST_Request;
use Directorist\Enums\Order\Status;
use Directorist\DTO\Order\DTO as OrderDTO;
use Directorist\Utils\Template;

class FeaturedListingCheckout {
    const CHECKOUT_TYPE                  = 'featured_listing';
    const PUBLISH_AFTER_PAYMENT_META_KEY = '_directorist_featured_publish_after_payment';

    public function __construct() {
        add_filter( 'directorist_order_data', [ $this, 'handle_order_data' ] );
        add_filter( 'directorist_payment_receipt_order_items', [$this, 'handle_payment_receipt_order_items'], 10, 2 );

        add_action( 'plugins_loaded', [ $this, 'register_hooks' ], 20 );
    }

    public function register_hooks() {
        if ( directorist_is_force_disabled_featured_listings() ) {
            return;
        }

        add_filter( 'directorist_checkout_types', [$this, 'add_checkout_type'] );
        add_action( 'directorist_after_order_update', [$this, 'handle_after_order_update'], 10, 2 );
        add_action( 'directorist_order_paid_after_commit', [ $this, 'notify_order_completed' ] );
        add_filter( 'directorist_checkout_validation', [$this, 'validate_checkout'], 10, 2 );
        add_action( 'directorist_checkout_table', [$this, 'handle_checkout_table'], 10, 4 );
        add_filter( 'directorist_checkout_subtotal', [$this, 'handle_checkout_subtotal'], 10, 3 );
        add_action( 'directorist_checkout_create_order', [$this, 'handle_checkout_create_order'], 10, 3 );
        add_filter( 'directorist_checkout_product_name', [$this, 'handle_checkout_product_name'], 10, 2 );
        add_filter( 'directorist_insert_listing_data', [ $this, 'handle_listing_submission_status' ], 10, 2 );
        add_filter( 'directorist_update_listing_data', [ $this, 'handle_listing_submission_status' ], 10, 2 );
        add_filter( 'directorist_ajax_listing_submission_response', [ $this, 'handle_listing_submission_response_data' ], 10, 2 );
        add_filter( 'directorist_listing_update_args_after_preview', [ $this, 'handle_listing_status_after_preview' ], 10, 2 );
        add_action( 'atbdp_before_renewal', [ $this, 'clear_pending_publication' ] );
    }

    public function handle_listing_submission_status( array $data, array $request ): array {
        $listing_id  = (int) ( $data['ID'] ?? 0 );
        $post_status = $data['post_status'] ?? '';

        if ( 'publish' === $post_status
            && 'featured' === ( $request['listing_type'] ?? '' )
            && directorist_is_featured_listing_enabled( [ 'type' => 'featured_listing_checkout' ] )
            && ( ! $listing_id || ! directorist_order_repository()->listing_has_paid_featured_order( $listing_id ) ) ) {
            // Save the original eligibility together with the pending status.
            $data['meta_input'][ self::PUBLISH_AFTER_PAYMENT_META_KEY ] = '1';
            $data['post_status'] = 'pending';
        } elseif ( $listing_id && ( 'pending' === $post_status || metadata_exists( 'post', $listing_id, self::PUBLISH_AFTER_PAYMENT_META_KEY ) ) ) {
            // An edit can invalidate an earlier payment hold.
            $data['meta_input'][ self::PUBLISH_AFTER_PAYMENT_META_KEY ] = '0';
        }

        return $data;
    }

    public function handle_listing_submission_response_data( array $data, array $request ) {
        $featured_enabled = directorist_is_featured_listing_enabled( [ 'type' => 'featured_listing_checkout' ] );
        
        if ( ! $featured_enabled ) {
            return $data;
        }

        $listing_id          = (int) $data['id'];
        $is_featured_listing = isset( $request['listing_type'] ) && 'featured' === $request['listing_type'];

        if ( ! $is_featured_listing ) {
            return $data;
        }

        if ( directorist_order_repository()->listing_has_paid_featured_order( $listing_id ) ) {
            return $data;
        }

        $post_status = get_post_status( $listing_id );
        if ( 'pending' !== $post_status || ! metadata_exists( 'post', $listing_id, self::PUBLISH_AFTER_PAYMENT_META_KEY ) ) {
            update_post_meta( $listing_id, self::PUBLISH_AFTER_PAYMENT_META_KEY, 'publish' === $post_status ? '1' : '0' );
        }

        directorist_set_listing_featured( $listing_id, false );
        if ( 'pending' !== $post_status ) {
            directorist_set_listing_status( $listing_id, 'pending' );
        }

        $data['redirect_url'] = directorist_get_checkout_page_url( self::CHECKOUT_TYPE, [ 'listing_id' => $listing_id ] );
        $data['need_payment'] = true;

        return $data;
    }

    public function handle_listing_status_after_preview( array $args ): array {
        $listing_id    = $args['ID'];
        $checkout_type = isset( $_GET['checkout_type'] ) ? sanitize_text_field( wp_unslash( $_GET['checkout_type'] ) ) : '';

        if ( self::CHECKOUT_TYPE !== $checkout_type ) {
            return $args;
        }

        if ( directorist_order_repository()->listing_has_paid_featured_order( $listing_id ) ) {
            return $args;
        }

        if ( 'pending' !== get_post_status( $listing_id ) || ! empty( $args['edited'] ) ) {
            $can_publish = 'publish' === $args['post_status'] && empty( $args['edited'] );
            update_post_meta( $listing_id, self::PUBLISH_AFTER_PAYMENT_META_KEY, $can_publish ? '1' : '0' );
        }

        $args['post_status'] = 'pending';

        return $args;
    }

    public function clear_pending_publication( $listing_id ) {
        if ( 'pending' === get_post_status( $listing_id ) || metadata_exists( 'post', $listing_id, self::PUBLISH_AFTER_PAYMENT_META_KEY ) ) {
            update_post_meta( $listing_id, self::PUBLISH_AFTER_PAYMENT_META_KEY, '0' );
        }
    }

    public function add_checkout_type( array $checkout_types ) {
        $checkout_types[] = self::CHECKOUT_TYPE;
        return $checkout_types;
    }

    public function validate_checkout( string $checkout_type, WP_REST_Request $request ) {
        if ( $checkout_type !== self::CHECKOUT_TYPE ) {
            return;
        }

        if ( ! $request->has_param( 'listing_id' ) ) {
            throw new Exception( __( 'Listing ID is required.', 'directorist' ) );
        }

        $listing_id = $request->get_param( 'listing_id' );

        if ( ! is_numeric( $listing_id ) || (float) $listing_id !== (float) (int) $listing_id || (int) $listing_id < 1 ) {
            throw new Exception( __( 'Invalid listing id.', 'directorist' ) );
        }

        $listing = get_post( (int) $listing_id );

        if ( ! $listing || $listing->post_type !== ATBDP_POST_TYPE ) {
            throw new Exception( __( 'Invalid listing id.', 'directorist' ) );
        }

        if ( ! directorist_user_can_checkout_listing( $listing->ID ) ) {
            throw new Exception( __( 'You do not have permission to pay for this listing.', 'directorist' ), 403 );
        }

        $price = get_directorist_option( 'featured_listing_price' );

        if ( ! is_numeric( $price ) || ! is_finite( (float) $price ) || (float) $price < 0 ) {
            throw new Exception( __( 'The featured listing price is not configured.', 'directorist' ), 400 );
        }
    }

    public function handle_checkout_table( string $checkout_type, float $total, float $subtotal, WP_REST_Request $request ) {
        if ( $checkout_type !== self::CHECKOUT_TYPE ) {
            return;
        }

        $listing = get_post( $request->get_param( 'listing_id' ) );

        Template::render(
            'checkout/featured_listing-summary', [
                'listing'  => $listing,
                'request'  => $request,
                'subtotal' => $subtotal
            ]
        );
    }

    public function handle_checkout_subtotal( float $subtotal, string $checkout_type, WP_REST_Request $request ) {
        if ( $checkout_type !== self::CHECKOUT_TYPE ) {
            return $subtotal;
        }
        return get_directorist_option( 'featured_listing_price' );
    }

    public function handle_checkout_create_order( OrderDTO $dto, string $checkout_type, WP_REST_Request $request ) {
        if ( $checkout_type !== self::CHECKOUT_TYPE ) {
            return;
        }

        $listing_id = (int) $request->get_param( 'listing_id' );
        $amount     = get_directorist_option( 'featured_listing_price' );

        $dto->set_listing_id( $listing_id )->set_is_featured_listing( 1 )->set_ref_type( self::CHECKOUT_TYPE )->set_amount( $amount )->set_sub_total( $amount );
    }

    public function handle_after_order_update( OrderDTO $dto, $old_order = null ) {
        if ( ! $this->is_featured_order( $dto ) ) {
            return;
        }

        if ( $dto->get_is_featured_listing() !== 1 ) {
            return;
        }

        // Gateway callbacks may run without a logged-in user. Validate the
        // persisted customer/listing relationship, including historical orders.
        if ( ! directorist_user_can_checkout_listing( $dto->get_listing_id(), $dto->get_user_id() ) ) {
            return;
        }

        if ( Status::PAID === $dto->get_status() ) {
            $order_expiration = $this->should_refresh_order_expiration( $dto, $old_order )
                ? $this->refresh_order_expiration( $dto )
                : null;

            directorist_set_listing_featured( $dto->get_listing_id(), true );

            // Only restore listings held for payment, not listings pending moderation.
            $listing = get_post( $dto->get_listing_id() );

            if ( $listing && $order_expiration ) {
                $this->update_listing_expiration( $listing, $order_expiration );
            }

            if ( $listing && 'pending' === $listing->post_status && $this->can_publish_after_payment( $listing ) ) {
                if ( directorist_set_listing_status( $listing->ID, 'publish' ) ) {
                    $this->clear_pending_publication( $listing->ID );
                }
            }
        } elseif ( ! directorist_order_repository()->listing_has_active_featured_entitlement( $dto->get_listing_id() ) ) {
            directorist_set_listing_featured( $dto->get_listing_id(), false );
        }
    }

    public function notify_order_completed( OrderDTO $dto ) {
        if ( ! $this->is_featured_order( $dto ) || 1 !== $dto->get_is_featured_listing()
            || ! directorist_user_can_checkout_listing( $dto->get_listing_id(), $dto->get_user_id() ) ) {
            return;
        }

        $order = directorist_order_repository()->single( $dto->get_id() );
        if ( $order ) {
            do_action( 'atbdp_order_completed', $dto->get_id(), $dto->get_listing_id(), $order );
        }
    }

    private function can_publish_after_payment( \WP_Post $listing ): bool {
        if ( get_post_meta( $listing->ID, \ATBDP_Add_Listing::RENEWAL_PENDING_META_KEY, true ) ) {
            return false;
        }

        // Older checkouts did not record why a listing was pending. Without an
        // explicit hold, an administrator must approve publication separately.
        return '1' === get_post_meta( $listing->ID, self::PUBLISH_AFTER_PAYMENT_META_KEY, true );
    }

    private function is_paid_transition( $old_order ): bool {
        return ! $old_order || ! isset( $old_order->status ) || Status::PAID !== $old_order->status;
    }

    private function should_refresh_order_expiration( OrderDTO $order, $old_order ): bool {
        return $this->is_paid_transition( $old_order ) || ! $order->is_initialized( 'expires_at' );
    }

    private function refresh_order_expiration( OrderDTO $order ) {
        $featured_days    = (int) get_directorist_option( 'featured_listing_time', 30 );
        $order_expiration = directorist_now()->add_days( $featured_days );

        $order->set_expires_at( $order_expiration );
        $expiration_update = ( new OrderDTO() )
            ->set_id( $order->get_id() )
            ->set_expires_at( $order_expiration );

        directorist_order_repository()->silent_update( $expiration_update );

        return $order_expiration;
    }

    private function update_listing_expiration( $listing, $order_expiration ) {
        if ( get_post_meta( $listing->ID, '_never_expire', true ) ) {
            return;
        }

        $listing_expiration      = get_post_meta( $listing->ID, '_expiry_date', true );
        $listing_expiration_date = $listing_expiration
            ? date_create_from_format( 'Y-m-d H:i:s', $listing_expiration, wp_timezone() )
            : false;

        if ( $listing_expiration_date
            && $listing_expiration === $listing_expiration_date->format( 'Y-m-d H:i:s' )
            && $listing_expiration_date->getTimestamp() >= $order_expiration->getTimestamp()
        ) {
            return;
        }

        update_post_meta( $listing->ID, '_expiry_date', $order_expiration->format( 'Y-m-d H:i:s' ) );
    }

    public function handle_payment_receipt_order_items( array $order_items, OrderDTO $order ) {
        if ( ! $this->is_featured_order( $order ) ) {
            return $order_items;
        }

        if ( $order->get_is_featured_listing() !== 1 ) {
            return $order_items;
        }

        $data = atbdp_get_featured_settings_array();

        $order_items[] = [
            'title' => $data['label'],
            'desc'  => $data['desc'],
            'price' => $order->get_sub_total()
        ];

        return $order_items;
    }

    public function handle_order_data( $order ) {
        if ( $order->ref_type !== self::CHECKOUT_TYPE ) {
            return $order;
        }

        $order->order_type = __( 'Featured Listing', 'directorist' );
        return $order;
    }

    public function handle_checkout_product_name( string $product_name, OrderDTO $dto ) {
        if ( ! $this->is_featured_order( $dto ) ) {
            return $product_name;
        }

        $listing = get_post( $dto->get_listing_id() );

        //translators: %s is the listing title
        return sprintf( __( 'Featured Listing: %s', 'directorist' ), $listing->post_title );
    }

    public function is_featured_order( OrderDTO $order_dto ): bool {
        if ( ! $order_dto->is_initialized( 'ref_type' ) || ! $order_dto->is_initialized( 'listing_id' ) ) {
            return false;
        }
        
        if ( self::CHECKOUT_TYPE !== $order_dto->get_ref_type() ) {
            return false;
        }

        return true;
    }
}
