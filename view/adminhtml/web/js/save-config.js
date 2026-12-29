require(['jquery', 'mage/url', 'mage/translate'], function ($, urlBuilder, $t) {
    // Extract admin URL from current location
    const currentUrl = window.location.href;
    const adminPathMatch = currentUrl.match(/(https?:\/\/[^\/]+\/[^\/]+)/);
    const adminBaseUrl = adminPathMatch ? adminPathMatch[1] : window.location.origin;
    const configUrl = adminBaseUrl + '/culqi_payment/payment/config';

    function getAllowedConfigOrigin(iframe) {
        if (!iframe || !iframe.dataset || !iframe.dataset.allowedOrigin) {
            return null;
        }
        try {
            const parsed = new URL(iframe.dataset.allowedOrigin);
            return parsed.protocol === 'https:' ? parsed.origin : null;
        } catch (error) {
            console.warn('[Culqi Admin] Origen de configuración inválido:', error && error.message ? error.message : 'invalid origin');
            return null;
        }
    }

    $('.toggle-payment-method').on('click', function () {
        const methodCode = $(this).data('method-code');
        const status = $(this).data('status'); // 1 for enable, 0 for disable

        $.ajax({
            url: configUrl,
            type: 'POST',
            data: {
                method_code: methodCode,
                status: status,
                form_key: window.FORM_KEY 
            },
            showLoader: true,
            success: function (response) {
                if (response.success) {
                    alert($t(response.message));
                    location.reload();
                } else {
                    alert($t(response.message));
                }
            },
            error: function () {
                alert($t('An error occurred while updating the payment method.'));
            }
        });
    });
    
    window.addEventListener('message', function(event) {
        const iframe = document.querySelector('#culqi-iframe-overlay iframe');
        const allowedOrigin = getAllowedConfigOrigin(iframe);
        if (
            !iframe ||
            !iframe.contentWindow ||
            !allowedOrigin ||
            event.origin !== allowedOrigin ||
            event.source !== iframe.contentWindow
        ) {
            return;
        }

        if (!event.data || typeof event.data !== 'object' || Array.isArray(event.data)) {
            return;
        }

        if (event.data.action === 'saveConfig') {
            const data = event.data.data;
            if (!data || typeof data !== 'object' || Array.isArray(data)) {
                return;
            }

            $.ajax({
                url: configUrl,
                type: 'POST',
                data: {
                    pluginStatus: data.pluginStatus,
                    publicKey: data.publicKey,
                    merchant: data.merchant,
                    rsa_pk_culqi: data.rsaPkCulqi,
                    rsa_sk_plugin: data.rsaSkPlugin,
                    payment_methods: data.paymentMethods,
                    method_code: 'culqi',
                    status: true,
                    form_key: window.FORM_KEY 
                },
                success: function(response) {
                    if (response && response.success) {
                        // Notify iframe that config was saved
                        event.source.postMessage({
                            action: 'configSaved',
                            success: true
                        }, event.origin);
                    } else {
                        event.source.postMessage({
                            action: 'configSaved',
                            success: false
                        }, event.origin);
                    }
                },
                error: function(xhr, status) {
                    console.warn('[Culqi Admin] Error al guardar configuración:', status);
                    // Notify iframe of error
                    event.source.postMessage({
                        action: 'configSaved',
                        success: false
                    }, event.origin);
                }
            });
        }
        
        if (event.data.action === 'reload') {
            location.reload();
        }
    }, false);
});
