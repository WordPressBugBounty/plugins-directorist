<?php
/**
 * @author  wpWax
 * @since   6.6
 * @version 8.6
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// Get conditional logic attributes using centralized method
$conditional_logic_attr = $listing_form->get_conditional_logic_attributes( $data );
$show_current_location  = 'openstreet' === get_directorist_option( 'select_listing_map', 'openstreet' );
?>

<div class="directorist-form-group directorist-form-address-field"<?php echo $conditional_logic_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Already escaped in get_conditional_logic_attributes() ?>>

    <?php $listing_form->field_label_template( $data );?>

    <div class="directorist-form-address-field__control<?php echo $show_current_location ? ' directorist-form-address-field__control--with-current-location' : ''; ?>">
        <input type="text" autocomplete="off" name="<?php echo esc_attr( $data['field_key'] ); ?>" id="<?php echo esc_attr( $data['field_key'] ); ?>" class="directorist-form-element directorist-location-js" value="<?php echo esc_attr( $data['value'] ); ?>" placeholder="<?php echo esc_attr( $data['placeholder'] ); ?>" <?php $listing_form->required( $data ); ?>>

        <div class="address_result"><ul></ul></div>

        <?php if ( $show_current_location ) : ?>
            <button
                type="button"
                class="directorist-listing-current-location"
                aria-label="<?php esc_attr_e( 'Use Current Location', 'directorist' ); ?>"
                title="<?php esc_attr_e( 'Use Current Location', 'directorist' ); ?>"
                data-location-error="<?php esc_attr_e( 'Your current location is unavailable. Please enter the address manually.', 'directorist' ); ?>"
            >
                <?php directorist_icon( 'fas fa-crosshairs' ); ?>
            </button>
        <?php endif; ?>
    </div>

    <?php if ( $show_current_location ) : ?>
        <span class="directorist-listing-location-status" role="status"></span>
    <?php endif; ?>

</div>
