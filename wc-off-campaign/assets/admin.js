jQuery(function ($) {
    var data = window.wcoffAdmin || {};
    var history = Array.isArray(data.history) ? data.history : [];
    var $admin = $('.wcoff-admin');

    if (!$admin.length) {
        return;
    }

    function textValue(key, fallback) {
        var value = data[key];
        return typeof value === 'string' && value.length ? value : fallback;
    }

    var Overrides = {
        init: function () {
            var self = this;
            $admin.on('input change', '.wcoff-override-input', function () {
                self.sync($(this));
            });

            $('.wcoff-override-input').each(function () {
                self.sync($(this));
            });
        },

        syncAll: function () {
            var self = this;
            $('.wcoff-override-input').each(function () {
                self.sync($(this));
            });
        },

        sync: function ($input) {
            var productId = $input.data('product-id');
            var defaultValue = parseInt($input.data('default'), 10);
            var value = parseInt($input.val(), 10);

            if (!productId) {
                return;
            }

            if (isNaN(value)) {
                $input.removeAttr('name');
                return;
            }

            if (value < 1 || value > 90) {
                $input.attr('name', 'wc_off_override[' + productId + ']');
                return;
            }

            if (value === defaultValue) {
                $input.removeAttr('name');
            } else {
                $input.attr('name', 'wc_off_override[' + productId + ']');
            }
        }
    };

    var Manual = {
        init: function () {
            this.$search = $('#wcoff-manual-search');
            this.$log = $('#wcoff-manual-log');
            this.$percent = $('#wcoff-manual-percent');
            this.$apply = $('#wcoff-manual-apply');
            this.mode = this.$apply.data('mode') || data.mode || 'sale';

            if (!this.$search.length) {
                return;
            }

            this.initSelectWoo();
            this.bindEvents();
            this.renderHistory(history);
        },

        initSelectWoo: function () {
            this.$search.selectWoo({
                dir: $('html').attr('dir') || 'rtl',
                minimumInputLength: 2,
                width: 'resolve',
                language: {
                    inputTooShort: function () {
                        return textValue('i18nInput', 'لطفاً حداقل دو حرف وارد کنید.');
                    },
                    searching: function () {
                        return data.i18n.searching;
                    },
                    noResults: function () {
                        return data.i18n.noResults;
                    }
                },
                ajax: {
                    url: data.ajaxUrl,
                    dataType: 'json',
                    delay: 250,
                    data: function (params) {
                        return {
                            action: 'wcoff_search_products',
                            term: params.term || '',
                            nonce: data.nonce
                        };
                    },
                    processResults: function (response) {
                        return response;
                    }
                }
            });
        },

        bindEvents: function () {
            var self = this;

            $('input[name="wc_off_mode"]').on('change', function () {
                self.mode = $(this).val();
                self.$apply.data('mode', self.mode);
            });

            this.$apply.on('click', function (event) {
                event.preventDefault();
                self.assignProduct();
            });

            this.$log.on('click', '.wcoff-manual-remove', function (event) {
                event.preventDefault();
                var $btn = $(this);
                var productId = $btn.data('product-id');
                var token = $btn.data('token');

                if (!productId || !token) {
                    return;
                }

                if (!window.confirm(textValue('i18nRemoveConfirm', 'این محصول حذف شود؟'))) {
                    return;
                }

                $btn.prop('disabled', true);

                $.post(data.ajaxUrl, {
                    action: 'wcoff_remove_manual_product',
                    nonce: data.nonce,
                    product_id: productId,
                    token: token
                }).done(function (response) {
                    if (response.success) {
                        self.updateHistory(response.data.log);
                        self.showMessage('success', response.data.message || textValue('i18nRemoveSuccess', 'محصول حذف شد.'));
                    } else if (response.data && response.data.message) {
                        self.showMessage('error', response.data.message);
                        $btn.prop('disabled', false);
                    }
                }).fail(function () {
                    self.showMessage('error', textValue('i18nError', 'خطایی رخ داد. دوباره تلاش کنید.'));
                    $btn.prop('disabled', false);
                });
            });
        },

        assignProduct: function () {
            var productId = this.$search.val();
            var percent = parseInt(this.$percent.val(), 10);
            var mode = this.mode || 'sale';

            if (!productId) {
                this.showMessage('error', textValue('i18nSelect', 'ابتدا یک محصول را انتخاب کنید.'));
                return;
            }

            if (!percent || percent < 1 || percent > 90) {
                this.showMessage('error', textValue('i18nPercent', 'درصد تخفیف معتبر نیست.'));
                return;
            }

            var self = this;
            this.$apply.prop('disabled', true);

            $.post(data.ajaxUrl, {
                action: 'wcoff_assign_product',
                nonce: data.nonce,
                product_id: productId,
                percent: percent,
                mode: mode
            }).done(function (response) {
                if (response.success) {
                    self.updateHistory(response.data.log);
                    if (response.data && response.data.message) {
                        self.showMessage('success', response.data.message);
                    }
                } else if (response.data && response.data.message) {
                    self.showMessage('error', response.data.message);
                }
            }).fail(function () {
                self.showMessage('error', textValue('i18nError', 'خطایی رخ داد. دوباره تلاش کنید.'));
            }).always(function () {
                self.$apply.prop('disabled', false);
            });
        },

        renderHistory: function (entries) {
            if (!this.$log.length) {
                return;
            }

            this.$log.empty();

            if (!entries.length) {
                return;
            }

            var $list = $('<ul class="wcoff-manual-history" />');
            entries.slice().reverse().forEach(function (entry) {
                var $item = $('<li class="wcoff-manual-item" />')
                    .attr('data-product-id', entry.product_id)
                    .attr('data-token', entry.token);

                $('<span class="wcoff-manual-title" />')
                    .text(entry.title || ('#' + (entry.product_id || '-')))
                    .appendTo($item);

                $('<span class="wcoff-manual-meta" />')
                    .text((entry.percent || 0) + '% (' + (entry.mode || '') + ')')
                    .appendTo($item);

                if (entry.timeAgo) {
                    $('<span class="wcoff-manual-time" />').text(entry.timeAgo).appendTo($item);
                }

                $('<button type="button" class="button-link-delete wcoff-manual-remove" />')
                    .text(textValue('i18nRemove', 'حذف'))
                    .attr('data-product-id', entry.product_id)
                    .attr('data-token', entry.token)
                    .appendTo($item);

                $list.append($item);
            });

            this.$log.append($list);
        },

        updateHistory: function (entries) {
            history = Array.isArray(entries) ? entries : [];
            this.renderHistory(history);
        },

        showMessage: function (type, message) {
            if (!this.$log.length) {
                return;
            }

            var $notice = $('<div class="wcoff-message" />').addClass(type).text(message);
            this.$log.prepend($notice);

            setTimeout(function () {
                $notice.fadeOut(200, function () {
                    $(this).remove();
                });
            }, 5000);
        }
    };

    var Processing = {
        init: function () {
            this.$form = $admin.find('form');
            this.$processing = $admin.find('.wcoff-processing');

            if (!this.$form.length || !this.$processing.length) {
                return;
            }

            this.bindEvents();
        },

        bindEvents: function () {
            var self = this;

            this.$form.on('click', '.wcoff-action-button', function () {
                self.$form.data('wcoffClicked', $(this));
            });

            this.$form.on('submit', function () {
                var $btn = self.$form.data('wcoffClicked');
                if (!$btn || !$btn.length) {
                    return;
                }

                var action = $btn.data('wcoff-loading');
                if (!action) {
                    return;
                }

                Overrides.syncAll();
                self.show(action);
                $btn.prop('disabled', true).addClass('disabled');
            });
        },

        show: function (action) {
            var messages = data.processingMessages || {};
            var text = messages[action] || messages.apply || '';

            if (!text) {
                return;
            }

            this.$processing.text(text).removeAttr('hidden');
        }
    };

    Overrides.init();
    Manual.init();
    Processing.init();
});
