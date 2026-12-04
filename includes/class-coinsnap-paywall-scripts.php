<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Coinsnap_Paywall_Scripts {
    public function __construct() {
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_scripts' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_frontend_scripts' ] );
    }

    public function enqueue_admin_scripts( $hook ) {
    // TODO: Add hash for caching purposes
    //  wp_enqueue_script('coinsnap-paywall-admin-settings',plugin_dir_url( __FILE__ ) . '../assets/js/settings.js',[ 'jquery' ],COINSNAP_PAYWALL_VERSION,true);

        wp_enqueue_style('coinsnap-paywall-admin-style',plugin_dir_url( __FILE__ ) . '../assets/css/admin.css', [], COINSNAP_PAYWALL_VERSION );
        $post_id = (filter_input(INPUT_GET,'post',FILTER_SANITIZE_FULL_SPECIAL_CHARS ))? filter_input(INPUT_GET,'post',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : '';
        
        $post_type = '';
        if(filter_input(INPUT_GET,'post_type',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) === 'paywall-shortcode'){
            $post_type = filter_input(INPUT_GET,'post_type',FILTER_SANITIZE_FULL_SPECIAL_CHARS );
        }
        elseif($post_id > 0){
            $post_data = get_post($post_id);
            $post_type = $post_data->post_type;
        }
        
        
        // The settings, transactions and logs pages use coinsnap-core's script (Coinsnap_Paywall_Admin::enqueue()).
        if($post_type === 'paywall-shortcode'){
            wp_enqueue_script('coinsnap-paywall-admin-script', plugin_dir_url( __FILE__ ) . '../assets/js/admin.js', [ 'jquery' ], COINSNAP_PAYWALL_VERSION, true);
            wp_localize_script(
                'coinsnap-paywall-admin-script',
                'coinsnap_paywall_ajax',
                ['ajax_url' => admin_url('admin-ajax.php'),'nonce' => wp_create_nonce( 'coinsnap-ajax-nonce'),'post' => $post_id]
            );
	}
    }

    public function enqueue_frontend_scripts() {
    //  Only load on pages with the 'paywall_payment' shortcode
        if ( get_post() ) {
            if ( has_shortcode( get_post()->post_content, 'paywall_payment' ) ) {
                // Retrieve the shortcode attributes from the post content
		$pattern = get_shortcode_regex( [ 'paywall_payment' ] );
		preg_match( "/$pattern/", get_post()->post_content, $matches );

		wp_enqueue_style( 'coinsnap-paywall-paywall', plugin_dir_url( __FILE__ ) . "../assets/css/paywall.css", [], COINSNAP_PAYWALL_VERSION );
		wp_enqueue_script( 'coinsnap-paywall-paywall', plugin_dir_url( __FILE__ ) . '../assets/js/paywall.js', [ 'jquery' ], COINSNAP_PAYWALL_VERSION, true );

		// Localize AJAX URL for the frontend script
		wp_localize_script( 'coinsnap-paywall-paywall', 'coinsnap_paywall_ajax', [ 'ajax_url' => admin_url( 'admin-ajax.php' ) ] );
            }
        }
    }
}

new Coinsnap_Paywall_Scripts();
