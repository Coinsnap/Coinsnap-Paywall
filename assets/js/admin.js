jQuery(document).ready(function ($){
    // Paywall edit screen: price step per currency, and the connection status in the meta box (checked on the
    // server; API keys never go to the browser). The settings page uses coinsnap-core's admin script.
    if($('#coinsnap_paywall_currency').length){
        
        setStep();
        $('#coinsnap_paywall_currency').change(
            function(){
                setStep();
            }    
        );
        
    }
    
    function serverConnectionCheck(){
        let data = {
            action: 'coinsnap_paywall_connection_handler',
            apiNonce: coinsnap_paywall_ajax.nonce,
            apiPost: coinsnap_paywall_ajax.post
        };

        jQuery.post( coinsnap_paywall_ajax.ajax_url, data, function( response ){
            let connectionCheckResponse = (typeof response === 'string') ? JSON.parse(response) : response;
            let resultClass = (connectionCheckResponse.result === true)? 'success' : 'error';
            $('.coinsnapConnectionStatus').empty().append($('<span>').addClass(resultClass).text(connectionCheckResponse.message));
        });
    }

    if($('.coinsnapConnectionStatus').length){
        serverConnectionCheck();
    }
    
    function setStep(){
        let step = 0.01;
        let currency = $('#coinsnap_paywall_currency').val();
        if(currency === 'RUB' || currency === 'JPY' || currency === 'SATS'){
            step = 1;
        }
        $('#coinsnap_paywall_price').attr('step', step);
}
    
});
  

    


