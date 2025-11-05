jQuery(function ($) {
    var $search = $('#wcoff-manual-search');
    if (!$search.length) {
        return;
    }

    var history = Array.isArray(wcoffAdmin.history) ? wcoffAdmin.history : [];

    function t(key, fallback) {
        var value = wcoffAdmin[key];
        return typeof value === 'string' && value.length ? value : fallback;
    }

    function renderHistory(entries) {
        var $container = $('#wcoff-manual-log');
        $container.empty();

        if (!entries.length) {
            var emptyText = t('i18nEmpty', 'هنوز محصولی به صورت دستی افزوده نشده است.');
            $container.append('<p class="description">' + emptyText + '</p>');
            return;
        }

        var $list = $('<ul class="wcoff-manual-history" />');
        entries.slice().reverse().forEach(function (entry) {
            var text = '#'.concat(entry.product_id || '-') + ' – ' + (entry.percent || 0) + '% (' + (entry.mode || '') + ') — ' + (entry.time || '');
            $list.append($('<li />').text(text));
        });
        $container.append($list);
    }

    function showMessage(type, message) {
        var $container = $('#wcoff-manual-log');
        var $notice = $('<div class="wcoff-message" />').addClass(type).text(message);
        $container.prepend($notice);
        setTimeout(function () {
            $notice.fadeOut(200, function () {
                $(this).remove();
            });
        }, 5000);
    }

    renderHistory(history);

    $search.selectWoo({
        dir: $('html').attr('dir') || 'rtl',
        minimumInputLength: 2,
        width: 'resolve',
        language: {
            inputTooShort: function () {
                return t('i18nInput', 'لطفاً حداقل دو حرف وارد کنید.');
            },
            searching: function () {
                return wcoffAdmin.i18n.searching;
            },
            noResults: function () {
                return wcoffAdmin.i18n.noResults;
            }
        },
        ajax: {
            url: wcoffAdmin.ajaxUrl,
            dataType: 'json',
            delay: 250,
            data: function (params) {
                return {
                    action: 'wcoff_search_products',
                    term: params.term || '',
                    nonce: wcoffAdmin.nonce
                };
            },
            processResults: function (data) {
                return data;
            }
        }
    });

    $('input[name="wc_off_mode"]').on('change', function () {
        $('#wcoff-manual-apply').data('mode', $(this).val());
    });

    $('#wcoff-manual-apply').on('click', function (event) {
        event.preventDefault();
        var productId = $search.val();
        var percent = parseInt($('#wcoff-manual-percent').val(), 10);
        var mode = $(this).data('mode') || 'sale';

        if (!productId) {
            showMessage('error', t('i18nSelect', 'ابتدا یک محصول را انتخاب کنید.'));
            return;
        }

        if (!percent || percent < 1 || percent > 90) {
            showMessage('error', t('i18nPercent', 'درصد تخفیف معتبر نیست.'));
            return;
        }

        $.post(wcoffAdmin.ajaxUrl, {
            action: 'wcoff_assign_product',
            nonce: wcoffAdmin.nonce,
            product_id: productId,
            percent: percent,
            mode: mode
        }).done(function (response) {
            if (response.success) {
                history = response.data.log || history;
                renderHistory(history);
                showMessage('success', response.data.message);
            } else if (response.data && response.data.message) {
                showMessage('error', response.data.message);
            }
        }).fail(function () {
            showMessage('error', t('i18nError', 'خطایی رخ داد. دوباره تلاش کنید.'));
        });
    });
});
