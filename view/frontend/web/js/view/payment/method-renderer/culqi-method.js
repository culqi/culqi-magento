define(
    [
        'Magento_Checkout/js/view/payment/default',
        'jquery',
        'Magento_Checkout/js/model/full-screen-loader',
        'mage/url',
        'Magento_Ui/js/modal/alert',
        'Magento_Customer/js/customer-data'
    ],
    function (Component, $, fullScreenLoader, urlBuilder, alert, customerData) {
        'use strict';
        return Component.extend({
            defaults: {
                template: 'Culqi_Pago/payment/culqi'
            },

            allowedGatewayDomains: ['culqi.com'],
            messageHandler: null,
            
            getMailingAddress: function () {
                return window.checkoutConfig.payment.checkmo.mailingAddress;
            },

            /**
             * Retrieve Magento CSRF form_key from checkoutConfig, DOM, or cookie.
             */
            getFormKey: function () {
                if (window.checkoutConfig && window.checkoutConfig.formKey) {
                    return window.checkoutConfig.formKey;
                }
                var inputKey = $('input[name="form_key"]').first().val();
                if (inputKey) {
                    return inputKey;
                }
                var match = document.cookie.match(/(?:^|;\s*)form_key=([^;]+)/);
                return match ? decodeURIComponent(match[1]) : '';
            },

            /**
             * Validate that a gateway URL uses HTTPS, has no credentials,
             * and belongs to an allowed Culqi domain.
             */
            isValidGatewayUrl: function (value) {
                if (typeof value !== 'string' || !value.trim()) {
                    return false;
                }

                try {
                    var url = new URL(value);
                    if (url.protocol !== 'https:' || url.username || url.password) {
                        return false;
                    }
                    var host = url.hostname.toLowerCase();
                    var domains = Array.isArray(this.allowedGatewayDomains) && this.allowedGatewayDomains.length > 0
                        ? this.allowedGatewayDomains
                        : ['culqi.com'];

                    return domains.some(function (domain) {
                        var normalized = String(domain || '').toLowerCase();
                        return normalized && (host === normalized || host.endsWith('.' + normalized));
                    });
                } catch (error) {
                    console.warn('[Culqi] URL de pasarela inválida:', error && error.message ? error.message : 'invalid URL');
                    return false;
                }
            },
            
            /**
             * Place order action - overridden to show iframe instead of redirecting
             */
            placeOrder: function (data, event) {
                var self = this;
                
                if (event) {
                    event.preventDefault();
                }
                
                if (this.validate() && this.isPlaceOrderActionAllowed() === true) {
                    this.isPlaceOrderActionAllowed(false);
                    
                    // First, place the order via parent method
                    this.getPlaceOrderDeferredObject()
                        .done(function () {
                            // Order placed successfully, now create payment session
                            self.createPaymentSession();
                        })
                        .fail(function () {
                            self.isPlaceOrderActionAllowed(true);
                        });
                    
                    return true;
                }
                
                return false;
            },
            
            /**
             * Create payment session and show iframe
             */
            createPaymentSession: function () {
                var self = this;
                
                fullScreenLoader.startLoader();
                
                $.ajax({
                    url: urlBuilder.build('pago/payment/createsession'),
                    type: 'POST',
                    dataType: 'json',
                    data: {
                        form_key: self.getFormKey()
                    },
                    success: function (response) {
                        fullScreenLoader.stopLoader();

                        if (response && Array.isArray(response.allowed_domains) && response.allowed_domains.length > 0) {
                            self.allowedGatewayDomains = response.allowed_domains;
                        }
                        
                        if (response && response.success && response.redirect_url && self.isValidGatewayUrl(response.redirect_url)) {
                            self.showPaymentModal(response.redirect_url, response.payment_methods);
                        } else {
                            alert({
                                title: 'Error',
                                content: (response && response.error) || 'Unable to create payment session'
                            });
                            self.isPlaceOrderActionAllowed(true);
                        }
                    },
                    error: function () {
                        fullScreenLoader.stopLoader();
                        alert({
                            title: 'Error',
                            content: 'An error occurred while processing your payment'
                        });
                        self.isPlaceOrderActionAllowed(true);
                    }
                });
            },
            
            /**
             * Show payment modal with iframe
             */
            showPaymentModal: function (gatewayUrl, paymentMethods) {
                var self = this;

                if (!this.isValidGatewayUrl(gatewayUrl)) {
                    alert({
                        title: 'Error',
                        content: 'Unable to create payment session'
                    });
                    this.isPlaceOrderActionAllowed(true);
                    return;
                }

                // Clean up any previous modal or listener before creating a new one
                this.closePaymentModal();
                this.isPlaceOrderActionAllowed(false);

                // Build modal DOM safely without HTML string concatenation
                var modal = document.createElement('div');
                modal.id = 'culqi-payment-modal';
                modal.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;z-index:10000;';

                var loadingOverlay = document.createElement('div');
                loadingOverlay.id = 'culqi-loading-overlay';
                loadingOverlay.style.cssText = 'position:absolute;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.8);display:flex;align-items:center;justify-content:center;z-index:10001;';

                var loadingText = document.createElement('div');
                loadingText.style.cssText = 'color:white;font-size:18px;';
                loadingText.textContent = 'Cargando...';
                loadingOverlay.appendChild(loadingText);

                var iframe = document.createElement('iframe');
                iframe.id = 'culqi-payment-iframe';
                iframe.style.cssText = 'width:100%;height:100%;border:none;display:block;';
                iframe.src = gatewayUrl;

                modal.appendChild(loadingOverlay);
                modal.appendChild(iframe);
                document.body.appendChild(modal);
                
                // Hide loading overlay when iframe loads
                $(iframe).on('load', function () {
                    $('#culqi-loading-overlay').fadeOut(300, function () {
                        $(this).remove();
                    });
                });
                
                // ESC key handler
                $(document).on('keyup.culqimodal', function (e) {
                    if (e.key === 'Escape') {
                        self.closePaymentModal();
                    }
                });
                
                // Listen for postMessage strictly from the validated payment iframe
                this.messageHandler = function (event) {
                    var activeIframe = document.getElementById('culqi-payment-iframe');
                    if (
                        !activeIframe ||
                        !activeIframe.contentWindow ||
                        event.source !== activeIframe.contentWindow ||
                        !event.data ||
                        typeof event.data !== 'object' ||
                        Array.isArray(event.data)
                    ) {
                        return;
                    }

                    try {
                        var iframeSrc = activeIframe.getAttribute('src');
                        if (!self.isValidGatewayUrl(iframeSrc)) {
                            return;
                        }
                        var iframeUrl = new URL(iframeSrc);
                        if (iframeUrl.protocol !== 'https:' || event.origin !== iframeUrl.origin) {
                            return;
                        }
                    } catch (error) {
                        console.warn('[Culqi] No se pudo validar el origen del iframe:', error && error.message ? error.message : 'invalid origin');
                        return;
                    }

                    if (typeof event.data.redirectUrl === 'string' && event.data.redirectUrl.trim() !== '') {
                        // Payment completed, redirect to registersuccess then success page
                        $.ajax({
                            url: urlBuilder.build('pago/payment/registersuccess'),
                            type: 'POST',
                            dataType: 'json',
                            data: {
                                form_key: self.getFormKey()
                            },
                            success: function () {
                                window.location.href = urlBuilder.build('pago/payment/success');
                            }
                        });
                    } else if (event.data.action === 'closeModal') {
                        // Payment cancelled - restore cart and redirect back to checkout
                        $.ajax({
                            url: urlBuilder.build('pago/payment/restorecart'),
                            type: 'POST',
                            dataType: 'json',
                            data: {
                                form_key: self.getFormKey()
                            },
                            success: function () {
                                // Reload cart section to update counter
                                var sections = ['cart'];
                                customerData.invalidate(sections);
                                customerData.reload(sections, true);
                                self.closePaymentModal();
                                window.location.href = urlBuilder.build('checkout');
                            },
                            error: function () {
                                self.closePaymentModal();
                                window.location.href = urlBuilder.build('checkout');
                            }
                        });
                    }
                };
                window.addEventListener('message', this.messageHandler, false);
            },
            
            /**
             * Close payment modal
             */
            closePaymentModal: function () {
                if (this.messageHandler) {
                    window.removeEventListener('message', this.messageHandler, false);
                    this.messageHandler = null;
                }
                $('#culqi-payment-modal').remove();
                $(document).off('keyup.culqimodal');
                this.isPlaceOrderActionAllowed(true);
            }
        });
    }
);