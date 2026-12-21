//======================================================Price Format==============//
function ttbm_price_format(price) {
    if (typeof price === 'string') {
        price = Number(price);
    }
    price = price.toFixed(ttbm_num_of_decimal);
    let total_part = price.toString().split(".");
    total_part[0] = total_part[0].replace(/\B(?=(\d{3})+(?!\d))/g, ttbm_currency_thousands_separator);
    price = total_part.join(ttbm_currency_decimal);
    let price_text = '';
    if (ttbm_currency_position === 'right') {
        price_text = price + ttbm_currency_symbol;
    } else if (ttbm_currency_position === 'right_space') {
        price_text = price + '&nbsp;' + ttbm_currency_symbol;
    } else if (ttbm_currency_position === 'left') {
        price_text = ttbm_currency_symbol + price;
    } else {
        price_text = ttbm_currency_symbol + '&nbsp;' + price;
    }
    return price_text;
}
//=======================================================Loader==============//
function dLoader(target) {
    if (target.find('div[class*="dLoader"]').length < 1) {
        target.addClass('pRelative').append('<div class="dLoader"><span class="fas fa-spinner fa-pulse"></span></div>');
    }
}
function dLoader_xs(target) {
    if (target.find('div[class*="dLoader"]').length < 1) {
        target.addClass('pRelative').append('<div class="dLoader_xs"><span class="fas fa-spinner fa-pulse"></span></div>');
    }
}
function simpleSpinner(target) {
    if (target.find('div[class*="simpleSpinner"]').length < 1) {
        target.addClass('pRelative').append('<div class="simpleSpinner"><span class="fas fa-spinner fa-pulse"></span></div>');
    }
}
function simpleSpinnerRemove(target = jQuery('body')) {
    target.removeClass('noScroll');
    target.removeClass('pRelative').find('div[class*="simpleSpinner"]').remove();
}
function dLoaderBody() {
    let body = jQuery('body');
    if (body.find('div[class*="dLoader"]').length < 1) {
        body.addClass('noScroll').append('<div class="dLoader pFixed"><span class="fas fa-spinner fa-pulse"></span></div>');
    }
}
function dLoaderBody_xs() {
    let body = jQuery('body');
    if (body.find('div[class*="dLoader"]').length < 1) {
        body.addClass('noScroll').append('<div class="dLoader_xs pFixed"><span class="fas fa-spinner fa-pulse"></span></div>');
    }
}
function dLoader_circle(target) {
    if (target.find('div[class*="dLoader"]').length < 1) {
        target.addClass('pRelative').append('<div class="dLoader border_spin_loader"><span class="circle"></span></div>');
    }
}
function dLoader_xs_circle(target) {
    if (target.find('div[class*="dLoader"]').length < 1) {
        target.addClass('pRelative').append('<div class="dLoader_xs border_spin_loader"><span class="circle"></span></div>');
    }
}
function dLoaderRemove(target = jQuery('body')) {
    target.removeClass('noScroll');
    target.removeClass('pRelative').find('div[class*="dLoader"]').remove();
}
function placeholderLoader(target) {
    target.addClass('placeholderLoader');
}
function placeholderLoaderRemove(target) {
    target.removeClass('placeholderLoader');
}
//======================================================Page Scroll==============//
function pageScrollTo(target) {
    jQuery('html, body').animate({
        scrollTop: target.offset().top -= 150
    }, 1000);
}
//====================================================Load Date picker==============//
function ttbm_find_linked_date_hidden(visibleEl) {
    let $visible = jQuery(visibleEl);
    let $hidden = $visible.closest('label').find('input[type="hidden"]');
    if ($hidden.length) {
        return $hidden.first();
    }
    $hidden = $visible.closest('.ttbm-datetime-clear-wrap').find('input[type="hidden"]');
    if ($hidden.length) {
        return $hidden.first();
    }
    return $visible.siblings('input[type="hidden"]').first();
}
function ttbm_format_datepicker_value(date) {
    if (!date) {
        return '';
    }
    return date.getFullYear() + '-' + ('0' + (date.getMonth() + 1)).slice(-2) + '-' + ('0' + date.getDate()).slice(-2);
}
/**
 * Write a hidden date field, announcing it only when the value really moved.
 *
 * Every synthetic change() is dispatched against ~40 delegated handlers bound on
 * document, and jQuery re-tests each of their selectors at every ancestor level.
 * Firing it unconditionally for all 16 date fields cost ~400ms on each save --
 * and, because one of those listeners is the auto-save dirty tracker, it also
 * re-flagged the form as unsaved in the middle of the save that was reading it.
 *
 * A change event for a value that did not change carries no information, so real
 * edits still notify every listener exactly as before.
 */
function ttbm_set_linked_date_value($hidden, value) {
    if (($hidden.val() || '') === value) {
        return;
    }
    $hidden.val(value).trigger('change');
}
function ttbm_sync_visible_dates_to_hidden(parent) {
    parent = parent && parent.jquery ? parent : jQuery(parent || '.ttbm_style');
    if (!parent.length) {
        parent = jQuery('.ttbm_style');
    }
    parent.find('.date_type, .date_type_without_year').each(function () {
        let $visible = jQuery(this);
        let currentValue = ($visible.val() || '').trim();
        let $hidden = ttbm_find_linked_date_hidden($visible);
        if (!$hidden.length) {
            return;
        }
        if (!currentValue) {
            ttbm_set_linked_date_value($hidden, '');
            return;
        }
        if ($visible.hasClass('hasDatepicker')) {
            try {
                let selectedDate = $visible.datepicker('getDate');
                if (selectedDate) {
                    ttbm_set_linked_date_value($hidden, ttbm_format_datepicker_value(selectedDate));
                }
            } catch (err) {}
        }
    });
}
function ttbm_load_date_picker(parent = jQuery('.ttbm_style'), options = {}) {
    const incremental = options.incremental === true;
    const $parent = parent && parent.jquery ? parent : jQuery(parent);
    const initPicker = function (selector, config) {
        $parent.find(selector).each(function () {
            const $field = jQuery(this);
            if (incremental && $field.hasClass('hasDatepicker')) {
                return;
            }
            if ($field.hasClass('hasDatepicker')) {
                $field.removeClass('hasDatepicker').removeAttr('id').removeData('datepicker').off();
            }
            $field.datepicker(config);
        });
    };

    initPicker('.date_type', {
            dateFormat: ttbm_date_format,
            autoSize: true,
            changeMonth: true,
            changeYear: true,
            onSelect: function (dateString, data) {
                let date = data.selectedYear + '-' + ('0' + (parseInt(data.selectedMonth) + 1)).slice(-2) + '-' + ('0' + parseInt(data.selectedDay)).slice(-2);
                let $hidden = ttbm_find_linked_date_hidden(this);
                if ($hidden.length) {
                    $hidden.val(date).trigger('change');
                }
            },
        });
    initPicker('.date_type_without_year', {
            dateFormat: ttbm_date_format_without_year,
            autoSize: true,
            changeMonth: true,
            changeYear: false,
            onSelect: function (dateString, data) {
                let date = ('0' + (parseInt(data.selectedMonth) + 1)).slice(-2) + '-' + ('0' + parseInt(data.selectedDay)).slice(-2);
                let $hidden = ttbm_find_linked_date_hidden(this);
                if ($hidden.length) {
                    $hidden.val(date).trigger('change');
                }
            }
        });
    // Clear hidden field when visible date field is cleared - using event delegation for better reliability
    $parent.off('input.ttbm_clear_date change.ttbm_clear_date blur.ttbm_clear_date', '.date_type, .date_type_without_year');
    $parent.on('input.ttbm_clear_date change.ttbm_clear_date blur.ttbm_clear_date', '.date_type, .date_type_without_year', function() {
        let $this = jQuery(this);
        let currentValue = $this.val();
        if (!currentValue || currentValue.trim() === '') {
            let $hiddenField = ttbm_find_linked_date_hidden($this);
            if ($hiddenField.length) {
                $hiddenField.val('').trigger('change');
            }
        }
    });
    // Ensure cleared dates are saved before form submission
    let $form = $parent.closest('form');
    if ($form.length === 0) {
        $form = jQuery('#post, #post-form, form[name="post"]');
    }
    if ($form.length > 0) {
        $form.off('submit.ttbm_clear_dates').on('submit.ttbm_clear_dates', function() {
            ttbm_sync_visible_dates_to_hidden($parent);
            $parent.find('.date_type, .date_type_without_year').each(function() {
                let $this = jQuery(this);
                let currentValue = $this.val();
                if (!currentValue || currentValue.trim() === '') {
                    let $hiddenField = ttbm_find_linked_date_hidden($this);
                    if ($hiddenField.length && $hiddenField.val()) {
                        $hiddenField.val('');
                    }
                }
            });
        });
    }
}
function ttbm_alert($this, attr = 'alert') {
    alert($this.data(attr));
}
//=====================================================Load initial=================//
(function ($) {
    "use strict";
    $(document).ready(function () {
        $(".ttbm_style .date_type,.ttbm_style .date_type_without_year").on("keydown", function(e) {
            e.preventDefault();
        });
        ttbm_init_admin_tab_shell();
        
        // Clear hidden date fields when visible fields are cleared - global handler for WordPress admin
        function clearEmptyDateFields() {
            $('.date_type, .date_type_without_year').each(function() {
                let $this = $(this);
                let currentValue = $this.val();
                if (!currentValue || currentValue.trim() === '') {
                    let $hiddenField = ttbm_find_linked_date_hidden($this);
                    if ($hiddenField.length && $hiddenField.val()) {
                        $hiddenField.val('');
                    }
                }
            });
        }
        
        // Sync visible dates to hidden fields before WordPress save/update.
        // When ttbm-autosave.js owns the save it prepares the form itself, so
        // preparing again here would only re-run the blocking helper XHRs.
        $(document).on('click', '#publish, #save-post, input[name="save"], input[name="publish"], .ttbm-header-publish', function() {
            if (window.ttbmAutosaveHandlesSave === true) {
                return;
            }
            if (typeof window.ttbmPrepareTourSettingsFormForSubmit === 'function') {
                window.ttbmPrepareTourSettingsFormForSubmit();
            } else {
                ttbm_sync_visible_dates_to_hidden();
                clearEmptyDateFields();
                if (typeof updateCheckedTopPicksDealsHolder === 'function') {
                    updateCheckedTopPicksDealsHolder();
                }
                if (typeof updateCheckedActivitiesHolder === 'function') {
                    updateCheckedActivitiesHolder();
                }
            }
        });
    });
}(jQuery));
//====================================================================Safe navigation=================//
/**
 * Return a [data-href] value as an absolute http(s) URL, or '' when it uses any
 * other scheme. The value can come from post content, so a javascript:, data:
 * or vbscript: URL must never reach window.location. The URL parser (not a
 * regex) decides the scheme, so whitespace or control-character tricks such as
 * "java\tscript:" are normalised before the check.
 */
function ttbm_safe_href(href) {
    if (href === undefined || href === null) {
        return '';
    }
    href = String(href).trim();
    if (!href) {
        return '';
    }
    try {
        let url = new URL(href, window.location.href);
        if (url.protocol === 'http:' || url.protocol === 'https:') {
            return url.href;
        }
    } catch (error) {
        return '';
    }
    return '';
}
//====================================================================Load Bg Image=================//
function ttbm_normalize_bg_url(bg_url) {
    if (!bg_url || bg_url.width === 0 || bg_url === 'undefined') {
        return typeof ttbm_empty_image_url !== 'undefined' ? ttbm_empty_image_url : '';
    }
    return bg_url;
}
function ttbm_apply_bg_image(target, bg_url) {
    target = target && target.jquery ? target : jQuery(target);
    if (!target.length) {
        return;
    }
    bg_url = ttbm_normalize_bg_url(bg_url);
    if (!bg_url) {
        dLoaderRemove(target);
        return;
    }
    let currentBg = target.css('background-image') || '';
    if (currentBg !== 'none' && currentBg.indexOf(bg_url) !== -1) {
        dLoaderRemove(target);
        return;
    }
    let finished = false;
    function finish() {
        if (finished) {
            return;
        }
        finished = true;
        target.css({
            'background-image': 'url("' + bg_url + '")',
            'background-size': 'cover',
            'background-position': 'center',
            'background-repeat': 'no-repeat'
        });
        dLoaderRemove(target);
    }
    let img = new Image();
    img.onload = finish;
    img.onerror = finish;
    img.src = bg_url;
    if (img.complete && img.naturalWidth > 0) {
        finish();
    }
}
function ttbm_should_skip_details_loader(target) {
    return target.closest('.ttbm_details_page .superSlider, .ttbm_smart_gallery .superSlider, .ttbm_hero .superSlider').length > 0;
}
/**
 * Preload one image URL (warm cache before paint).
 * Uses decode() when available so we wait for real paint readiness, not just network.
 * @return {jQuery.Promise}
 */
function ttbm_preload_image_url(bg_url) {
    let deferred = jQuery.Deferred();
    bg_url = ttbm_normalize_bg_url(bg_url);
    if (!bg_url) {
        deferred.resolve();
        return deferred.promise();
    }
    let img = new Image();
    function done() {
        if (deferred.state() === 'pending') {
            deferred.resolve();
        }
    }
    img.onerror = done;
    img.onload = function () {
        if (typeof img.decode === 'function') {
            img.decode().then(done).catch(done);
        } else {
            done();
        }
    };
    img.src = bg_url;
    if (img.complete && img.naturalWidth > 0) {
        if (typeof img.decode === 'function') {
            img.decode().then(done).catch(done);
        } else {
            done();
        }
    }
    return deferred.promise();
}
/**
 * Preload every gallery + showcase thumb in a superSlider together, then
 * reveal them as one unit so thumbs never flash empty/broken individually.
 * Works even while the details-page skeleton has visibility:hidden (:visible false).
 * @return {jQuery.Promise}
 */
function ttbm_prepare_super_slider($slider) {
    $slider = $slider && $slider.jquery ? $slider : jQuery($slider);
    if (!$slider.length) {
        return jQuery.Deferred().resolve().promise();
    }
    let existing = $slider.data('ttbmImagesReadyPromise');
    if (existing) {
        return existing;
    }
    $slider.addClass('ttbm-awaiting-images').removeClass('is-images-ready');

    let urls = [];
    $slider.find('[data-bg-image]').each(function () {
        let url = ttbm_normalize_bg_url(jQuery(this).attr('data-bg-image') || jQuery(this).data('bg-image'));
        if (url && urls.indexOf(url) === -1) {
            urls.push(url);
        }
    });

    let waits = urls.length ? urls.map(ttbm_preload_image_url) : [jQuery.Deferred().resolve().promise()];
    let ready = jQuery.when.apply(jQuery, waits).always(function () {
        $slider.find('[data-bg-image]').each(function () {
            let $el = jQuery(this);
            let url = ttbm_normalize_bg_url($el.attr('data-bg-image') || $el.data('bg-image'));
            if (!url) {
                return;
            }
            // Force paint from warm cache — do not early-exit on existing inline styles.
            $el.css({
                'background-image': 'url("' + url + '")',
                'background-size': 'cover',
                'background-position': 'center',
                'background-repeat': 'no-repeat'
            });
            dLoaderRemove($el);
        });
        let $allItem = $slider.find('.sliderAllItem').first();
        if ($allItem.length) {
            ttbm_slider_resize($allItem);
        }
        // Double rAF so browsers commit background paint before we fade in.
        window.requestAnimationFrame(function () {
            window.requestAnimationFrame(function () {
                $slider.removeClass('ttbm-awaiting-images').addClass('is-images-ready');
            });
        });
    });
    $slider.data('ttbmImagesReadyPromise', ready);
    return ready;
}
function ttbm_prepare_all_super_sliders(scope) {
    let $scope = scope && scope.jquery ? scope : (scope ? jQuery(scope) : jQuery('body'));
    let waits = [];
    $scope.find('.superSlider').addBack('.superSlider').each(function () {
        waits.push(ttbm_prepare_super_slider(jQuery(this)));
    });
    return waits.length ? jQuery.when.apply(jQuery, waits) : jQuery.Deferred().resolve().promise();
}
function ttbm_loadBgImage(scope) {
    let $roots = scope && scope.jquery ? scope : (scope ? jQuery(scope) : null);
    if (!$roots || !$roots.length) {
        $roots = jQuery('body').find('div.ttbm_style');
    }
    $roots.each(function () {
        let $root = jQuery(this);
        // Include .superSlider images even when hidden under the details skeleton
        // (jQuery :visible is false for visibility:hidden).
        $root.find('[data-bg-image]').each(function () {
            let target = jQuery(this);
            let inSlider = target.closest('.superSlider').length > 0;
            if (!inSlider && !target.is(':visible')) {
                return;
            }
            if (target.closest('.sliderAllItem').length === 0) {
                let bg_url = ttbm_normalize_bg_url(target.data('bg-image'));
                let currentBg = target.css('background-image') || '';
                if (!bg_url) {
                    dLoaderRemove(target);
                    return;
                }
                if (currentBg !== 'none' && currentBg.indexOf(bg_url) !== -1) {
                    dLoaderRemove(target);
                    return;
                }
                let height = target.outerHeight();
                if (height === 0 && !inSlider) {
                    ttbm_resize_bg_image_area(target, bg_url);
                }
                ttbm_apply_bg_image(target, bg_url);
            }
        });
        $root.find('.sliderAllItem').each(function () {
            let target = jQuery(this);
            if (!target.is(':visible') && target.closest('.superSlider').length === 0) {
                return;
            }
            ttbm_slider_resize(target);
        });
        ttbm_prepare_all_super_sliders($root);
    });
    return true;
}
//====================================================================Load Cart Bg Image=================//
function ttbm_loadCartBgImage() {
    jQuery('body').find('.bg_image_area [data-bg-image]:visible').each(function () {
        let target = jQuery(this);
        // Skip if already inside ttbm_style (handled by ttbm_loadBgImage)
        if (target.closest('.ttbm_style').length > 0) {
            return;
        }
        // Skip if inside slider
        if (target.closest('.sliderAllItem').length === 0) {
            let width = target.outerWidth();
            let height = target.outerHeight();
            if (!target.css('background-image') || target.css('background-image') === 'none' || target.css('background-image') === 'rgba(0, 0, 0, 0)' || width === 0 || height === 0) {
                let bg_url = target.data('bg-image');
                if (!bg_url || bg_url === '' || bg_url === 'undefined') {
                    bg_url = typeof ttbm_empty_image_url !== 'undefined' ? ttbm_empty_image_url : '';
                }
                if (bg_url) {
                    if (target.outerHeight() === 0) {
                        ttbm_resize_bg_image_area(target, bg_url);
                    }
                    ttbm_apply_bg_image(target, bg_url);
                } else {
                    dLoaderRemove(target);
                }
            }
        }
    });
    return true;
}
/**
 * Start Select2 on the plugin's own <select> elements. Use this, never .select2() directly.
 *
 * Select2 lets an element's data-* attributes override the options passed in code, and
 * it hands dropdownParent to jQuery(), which builds elements from an HTML string. Post
 * content may carry any class and data-* on a <span> or <div>, so anything that is not a
 * <select> is skipped and the attributes naming a parent, an adapter or a URL are dropped.
 */
function ttbm_init_select2($elements, options = {}) {
    if (!jQuery.fn.select2) {
        return;
    }
    $elements.filter('select').each(function () {
        let $select = jQuery(this);
        if ($select.hasClass('select2-hidden-accessible')) {
            return;
        }
        Array.from(this.attributes).forEach(function (attribute) {
            if (/^data-(dropdown|ajax|select2)/.test(attribute.name)) {
                $select.removeAttr(attribute.name);
            }
        });
        $select.removeData('dropdownParent').select2(options);
    });
}
function ttbm_init_dynamic_ui(scope = jQuery(document), options = {}) {
    let $scope = scope && scope.jquery ? scope : jQuery(scope);
    if (!$scope.length) {
        return;
    }

    const light = options.light === true;
    let $dateScope = $scope.filter('.ttbm_style');
    if (!$dateScope.length) {
        $dateScope = $scope.find('.ttbm_style');
    }
    if (!$dateScope.length) {
        $dateScope = $scope.closest('.ttbm_style');
    }
    if (!$dateScope.length) {
        $dateScope = $scope;
    }

    ttbm_load_date_picker($dateScope, { incremental: light });

    // The front end calls this with the whole document, so only selects inside the
    // plugin's own containers count there. Admin screens hold no post content.
    let $selects = $scope.find('select.ttbm_select2');
    if (!jQuery('body').hasClass('wp-admin')) {
        $selects = $selects.filter(function () {
            return jQuery(this).closest('.ttbm_style').length > 0;
        });
    }
    ttbm_init_select2($selects);

    if (!light) {
        ttbm_loadBgImage($scope);
        ttbm_loadCartBgImage();
    }
}

function ttbm_init_admin_tab_shell() {
    const $shell = jQuery('#ttbm_meta_box_panel, #ttbm_content.ttbm_configuration');
    if (!$shell.length) {
        ttbm_init_dynamic_ui(jQuery(document));
        return;
    }

    ttbm_init_dynamic_ui($shell.find('.ttbm-right-sidebar, .tabLists'));
}
function ttbm_resize_bg_image_area(target, bg_url) {
    let tmpImg = new Image();
    tmpImg.src = bg_url;

    function applyHeight() {
        if (tmpImg.naturalWidth > 0) {
            let height = target.outerWidth() * tmpImg.naturalHeight / tmpImg.naturalWidth;
            target.attr('data-ttbm-resized', 'true');
            target.css({"min-height": height});
        }
        dLoaderRemove(target);
    }

    // If the browser already has the image in cache, resolve immediately (no network wait).
    if (tmpImg.complete && tmpImg.naturalWidth > 0) {
        applyHeight();
        return;
    }
    jQuery(tmpImg).one('load error', applyHeight);
}
(function ($) {
    let bg_image_load = false;
    $(document).ready(function () {
        $('body').find('div.ttbm_style [data-bg-image]').each(function () {
            let target = $(this);
            if (ttbm_should_skip_details_loader(target)) {
                return;
            }
            let bg_url = ttbm_normalize_bg_url(target.data('bg-image'));
            let currentBg = target.css('background-image') || '';
            if (currentBg !== 'none' && bg_url && currentBg.indexOf(bg_url) !== -1) {
                return;
            }
            dLoader(target);
        });
        $('body').find('div.ttbm_style .superSlider .sliderAllItem').each(function () {
            ttbm_slider_resize(jQuery(this));
        });
        ttbm_prepare_all_super_sliders('body');
        $(window).on('load', function () {
            load_initial();
            ttbm_details_placeholder_remove();
        });
        let loadInitialTimer = null;
        $(document).on('scroll', function () {
            if (loadInitialTimer) {
                clearTimeout(loadInitialTimer);
            }
            loadInitialTimer = setTimeout(load_initial, 150);
        });
        load_initial();
        setTimeout(ttbm_details_placeholder_remove, 4500);
    });
    $(document).on('click', 'div.ttbm_style [data-href]', function (e) {
        if ($(e.target).closest('.ttbm-gc-wishlist').length) return;
        let href = ttbm_safe_href($(this).data('href'));
        if (href) {
            window.location.href = href;
        }
    });
    $(window).on('load', function () {
        $('body').find('div.ttbm_style [data-bg-image]:visible').each(function () {
            let target = $(this);
            if (target.closest('.sliderAllItem').length > 0) {
                return;
            }
            let bg_url = ttbm_normalize_bg_url(target.data('bg-image'));
            let currentBg = target.css('background-image') || '';
            if (currentBg !== 'none' && bg_url && currentBg.indexOf(bg_url) !== -1) {
                dLoaderRemove(target);
                return;
            }
            if (target.outerHeight() === 0 && bg_url) {
                ttbm_resize_bg_image_area(target, bg_url);
            } else {
                ttbm_apply_bg_image(target, bg_url);
            }
        });
        jQuery('body').find('div.ttbm_style .sliderAllItem:visible').each(function () {
            ttbm_slider_resize(jQuery(this));
        });
        ttbm_loadCartBgImage();
        $('body').find('.ttbm_details_page [data-bg-image]').each(function () {
            dLoaderRemove($(this));
        });
        ttbm_details_placeholder_remove();
    });
    $(window).on('resize', function () {
        // On resize, recalculate only elements that were previously JS-sized (data-ttbm-resized).
        // Elements with fixed CSS heights are intentionally excluded to avoid layout jank.
        $('body').find('div.ttbm_style [data-bg-image][data-ttbm-resized]:visible').each(function () {
            let target = $(this);
            if (target.closest('.sliderAllItem').length === 0) {
                let bg_url = target.data('bg-image');
                if (!bg_url || bg_url.width === 0 || bg_url.width === 'undefined') {
                    bg_url = ttbm_empty_image_url;
                }
                ttbm_resize_bg_image_area(target, bg_url);
            }
        });
        jQuery('body').find('div.ttbm_style .sliderAllItem:visible').each(function () {
            ttbm_slider_resize(jQuery(this));
        });
        ttbm_loadCartBgImage();
    });
    function load_initial() {
        ttbm_loadBgImage();
        jQuery('body').find('div.ttbm_style .sliderAllItem:visible').each(function () {
            ttbm_slider_resize(jQuery(this));
        });
        if (!bg_image_load) {
            bg_image_load = true;
            placeholderLoaderRemove($('.ttbm_style.placeholderLoader').not('.ttbm_details_page_loader'));
        }
        if (typeof window.ttbmInitTopSearchSelects === 'function') {
            window.ttbmInitTopSearchSelects();
        }
        ttbm_loadCartBgImage();
    }
    function ttbm_details_placeholder_remove() {
        let $loader = $('.ttbm_style.ttbm_details_page_loader');
        if (!$loader.length) {
            return;
        }
        if ($loader.data('ttbmDetailsPlaceholderRemoving')) {
            return;
        }
        $loader.data('ttbmDetailsPlaceholderRemoving', true);

        let finished = false;
        function finish() {
            if (finished) {
                return;
            }
            finished = true;
            placeholderLoaderRemove($loader);
        }

        // Wait for gallery + showcase thumbs to finish loading together, then
        // drop the page skeleton so nothing looks broken/missing.
        ttbm_prepare_all_super_sliders($loader).always(finish);
        setTimeout(finish, 8000);
    }
    // Load cart images on document ready
    $(document).ready(function () {
        setTimeout(function() {
            ttbm_loadCartBgImage();
        }, 100);
    });
    // Load cart images when WooCommerce cart is updated
    $(document.body).on('updated_cart_totals updated_wc_div', function() {
        setTimeout(function() {
            ttbm_loadCartBgImage();
        }, 100);
    });
    // Load cart images when mini cart is updated
    $(document.body).on('wc_fragment_refresh wc_fragments_refreshed', function() {
        setTimeout(function() {
            ttbm_loadCartBgImage();
        }, 100);
    });
    // Handle click events for cart bg_image_area
    $(document).on('click', '.bg_image_area[data-href]:not(.ttbm_style .bg_image_area)', function () {
        let href = ttbm_safe_href($(this).data('href'));
        if (href) {
            window.location.href = href;
        }
    });
}(jQuery));
(function ($) {
    "use strict";

    function initElementorWidget($scope) {
        ttbm_init_dynamic_ui($scope);
        setTimeout(function () {
            ttbm_init_dynamic_ui($scope);
        }, 150);
    }

    $(window).on('elementor/frontend/init', function () {
        if (typeof elementorFrontend === 'undefined' || !elementorFrontend.hooks) {
            return;
        }

        [
            'ttbm-tour-list-widget',
            'ttbm-tour-top-search-widget',
            'ttbm-tour-top-filter-widget',
            'ttbm-tour-location-list-widget',
            'ttbm-tour-search-result-widget',
            'ttbm-tour-hotel-list-widget',
            'ttbm-tour-registration-widget',
            'ttbm-tour-related-widget'
        ].forEach(function (widgetName) {
            elementorFrontend.hooks.addAction('frontend/element_ready/' + widgetName + '.default', initElementorWidget);
        });
    });
}(jQuery));
//=============================================================================Change icon and text=================//
function ttbm_content_icon_change(currentTarget) {
    let openIcon = currentTarget.data('open-icon');
    let closeIcon = currentTarget.data('close-icon');
    if (openIcon || closeIcon) {
        currentTarget.find('[data-icon]').toggleClass(closeIcon).toggleClass(openIcon);
    }
}
/**
 * Toggle the [data-text] label between data-open-text and data-close-text.
 * Both attributes are plain-text labels and can come from post content, so
 * they are read raw and written with .text(): markup in them is shown as
 * text and never becomes live DOM.
 */
function ttbm_content_text_change(currentTarget) {
    let openText = currentTarget.attr('data-open-text');
    openText = openText ? openText.toString() : '';
    let closeText = currentTarget.attr('data-close-text');
    closeText = closeText ? closeText.toString() : '';
    if (openText || closeText) {
        let textTarget = currentTarget.find('[data-text]');
        let text = textTarget.first().text();
        text = text ? text.toString() : '';
        if (text !== openText) {
            textTarget.text(openText);
        } else {
            textTarget.text(closeText);
        }
    }
}
function ttbm_content_class_change(currentTarget) {
    let clsName = currentTarget.data('add-class');
    if (clsName) {
        if (currentTarget.find('[data-class]').length > 0) {
            currentTarget.find('[data-class]').toggleClass(clsName);
        } else {
            currentTarget.toggleClass(clsName);
        }
    }
}
function ttbm_content_input_value_change(currentTarget) {
    currentTarget.find('[data-value]').each(function () {
        let value = jQuery(this).val();
        if (value) {
            jQuery(this).val('');
        } else {
            jQuery(this).val(jQuery(this).data('value'));
        }
        jQuery(this).trigger('change');
    });
}
function ttbm_all_content_change($this) {
    ttbm_loadBgImage();
    ttbm_content_class_change($this);
    ttbm_content_icon_change($this);
    ttbm_content_text_change($this);
    ttbm_content_input_value_change($this);
}
(function ($) {
    "use strict";
    $(document).on('click', '.ttbm_style .ttbm_load_more_text_area [data-read]', function (e) {
        e.stopPropagation();
        let parent = $(this).closest('.ttbm_load_more_text_area');
        // Swap the short and full text by moving the existing nodes between the
        // two spans. Nothing is serialised and re-parsed with .html(), so the
        // markup the plugin rendered is the only markup that is ever shown.
        let read_open = parent.find('[data-read-open]').first();
        let read_close = parent.find('[data-read-close]').first();
        if (read_open.length && read_close.length) {
            let open_nodes = read_open.contents().detach();
            let close_nodes = read_close.contents().detach();
            read_close.append(open_nodes);
            read_open.append(close_nodes);
        }
        ttbm_content_text_change($(this));
    });
    $(document).on('click', '.ttbm_style [data-all-change]', function () {
        ttbm_all_content_change($(this));
    });
    $(document).on('click', '.ttbm_style [data-icon-change]', function () {
        ttbm_content_icon_change($(this));
    });
    $(document).on('click', '.ttbm_style [data-text-change]', function () {
        ttbm_content_text_change($(this));
    });
    $(document).on('click', '.ttbm_style [data-class-change]', function () {
        ttbm_content_class_change($(this));
    });
    $(document).on('click', '.ttbm_style [data-value-change]', function () {
        ttbm_content_input_value_change($(this));
    });
    $(document).on('keyup change', '.ttbm_style [data-input-text]', function () {
        // The mirrored value is a typed (or data-value supplied) label: write it
        // as text, and match the mirror by attribute value instead of building a
        // selector out of the attribute.
        let input_value = $(this).val();
        let input_id = $(this).attr('data-input-text');
        $('[data-input-change]').filter(function () {
            return $(this).attr('data-input-change') === input_id;
        }).text(input_value);
    });
    $(document).on('keyup change', '.ttbm_style [data-target-same-input]', function () {
        let input_value = $(this).val();
        let input_id = $(this).data('target-same-input');
        $("[data-same-input='" + input_id + "']").each(function () {
            $(this).val(input_value);
        });
    });
}(jQuery));
//==============================================================================Qty inc dec================//
(function ($) {
    function ttbm_calculateTotalQtyPrice( current ) {
        let totalQty = 0;
        let totalPrice = 0;
        let terget = current.closest('.qtyIncDec').find('.ttbm_hotel_room_incDec')

        $('.ttbm_hotel_room_incDec').each(function () {
            const $input = $(this).find('.inputIncDec');
            const qty = parseInt($input.val()) || 0;
            const price = parseFloat($input.data('price')) || 0;
            totalQty += qty;
            totalPrice += qty * price;
            $(".tour_qty").text(totalQty);
            $(".tour_price").text(totalPrice);
        });
    }

    function ttbm_calculateTotalQtyPrice_new(current) {
        let totalQty = 0;
        let totalPrice = 0;

        // Find the parent table (mp_tour_ticket_type)
        let table = current.closest('.ttbm_hotel_lists_content');

        // Loop only inside that table
        table.find('.ttbm_hotel_room_incDec').each(function () {
            const $input = $(this).find('.inputIncDec');
            const qty = parseInt($input.val()) || 0;
            const price = parseFloat($input.data('price')) || 0;

            totalQty += qty;
            totalPrice += qty * price;
        });

        // Update only inside this table
        table.find(".tour_qty").text(totalQty);
        table.find(".tour_price").text(totalPrice);
    }

    "use strict";
    $(document).on("click", "div.ttbm_style .decQty ,div.ttbm_style .incQty", function () {
        let current = $(this);
        if (current.closest('.ttbm_smart_addon_qty').length) {
            return;
        }
        let target = current.closest('.qtyIncDec').find('input');
        let currentValue = parseInt(target.val());
        let value = current.hasClass('incQty') ? (currentValue + 1) : ((currentValue - 1) > 0 ? (currentValue - 1) : 0);
        let min = parseInt(target.attr('min'));
        let max = parseInt(target.attr('max'));
        target.parents('.qtyIncDec').find('.incQty , .decQty').removeClass('mpDisabled');
        if (value < min || isNaN(value) || value === 0) {
            value = min;
            target.parents('.qtyIncDec').find('.decQty').addClass('mpDisabled');
        }
        if (!isNaN(max) && max > 0 && value > max) {
            value = max;
            target.parents('.qtyIncDec').find('.incQty').addClass('mpDisabled');
        }
        target.val(value).trigger('change').trigger('input');
        ttbm_calculateTotalQtyPrice_new( current );
    });
}(jQuery));
//==============================================================================Input use as select================//
(function ($) {
    "use strict";
    $(document).on("click", "div.ttbm_style .ttbm_input_select .ttbm_input_select_list li", function (e) {
        e.preventDefault();
        let current = $(this);
        let parent = $(this).closest('.ttbm_input_select');
        let value = current.data('value');
        let text = current.html();
        parent.find('.ttbm_input_select_list').slideUp(250);
        if (parent.find('input[type="hidden"]').length > 0) {
            parent.find('input.formControl').val(text);
            parent.find('input[type="hidden"]').val(value).trigger('mp_change');
        } else {
            parent.find('input.formControl').val(value).trigger('mp_change');
        }
    });
    $(document).on({
        keyup: function () {
            let input = $(this).val().toLowerCase();
            $(this).closest('.ttbm_input_select').find('.ttbm_input_select_list li').each(function () {
                let input_length = input.length;
                $(this).toggle($(this).attr('data-value').toLowerCase().substring(0, input_length) === input);
            });
            $(this).closest('.ttbm_input_select').find('.ttbm_input_select_list').slideDown(200);
        },
        click: function () {
            $('body').find('.ttbm_input_select .ttbm_input_select_list').slideUp(250);
            let input = $(this).val().toLowerCase();
            $(this).closest('.ttbm_input_select').find('.ttbm_input_select_list li').each(function () {
                let data = $(this).attr('data-value').toLowerCase();
                if (!input || input === data) {
                    $(this).slideDown('fast');
                }
            });
            $(this).closest('.ttbm_input_select').find('.ttbm_input_select_list').slideDown(250);
        }
    }, 'div.ttbm_style .ttbm_input_select input.formControl');
}(jQuery));
//============================================================================Sticky================//
function ttbm_sticky_management() {
    if (jQuery('.ttbm_style .ttbm_sticky_area').length > 0) {
        window.onscroll = function () {
            jQuery('.ttbm_style .ttbm_sticky_area').each(function () {
                let body_width = jQuery('body').outerWidth();
                let scroll_top = jQuery(window).scrollTop();
                let current = jQuery(this);
                let target_scroll = current.find('.ttbm_sticky_on_scroll');
                let content_top = current.parent().offset().top;
                let parent = current.closest('.ttbm_sticky_section');
                let depend_height = parent.find('.ttbm_sticky_depend_area').innerHeight();
                let content_height = depend_height - Math.max(scroll_top - content_top, 0) - (target_scroll.offset().top - current.offset().top) - 100;
                if (body_width > 800 && scroll_top + 100 >= content_top) {
                    target_scroll.css('max-height', content_height);
                    if (!current.hasClass('mpSticky')) {
                        current.addClass('mpSticky').css('top', 100);
                    }
                } else {
                    target_scroll.css('max-height', content_height + 100);
                    current.removeClass('mpSticky');
                }
            });
        };
    }
}
(function ($) {
    "use strict";
    $(document).ready(function () {
        ttbm_sticky_management();
    });
}(jQuery));
//============================================================================Tabs================//
(function ($) {
    "use strict";
    function ttbm_get_post_id_for_tabs() {
        return $('input[name="post_ID"], #post_ID').first().val() || 'global';
    }
    function ttbm_get_tab_storage_key(parent) {
        if (!parent || parent.length < 1) {
            return '';
        }
        let bodyId = ($('body').attr('id') || 'ttbm_admin').replace(/[^a-zA-Z0-9_-]/g, '');
        let postId = ttbm_get_post_id_for_tabs();
        let tabIndex = $('.ttbm_style .ttbmTabs').index(parent);
        let firstTarget = parent.find('.tabLists:first [data-tabs-target]').first().data('tabs-target') || '';
        let keyPart = firstTarget.toString().replace(/[^a-zA-Z0-9_-]/g, '');
        if (!keyPart) {
            keyPart = 'tabs';
        }
        return 'ttbm_active_tab_' + bodyId + '_' + postId + '_' + keyPart + '_' + tabIndex;
    }
    function active_next_tab(parent, targetTab) {
        parent.height(parent.height());
        let tabsContent = parent.find('.tabsContentNext:first');
        let target_tabContent = tabsContent.children('[data-tabs-next="' + targetTab + '"]');
        let index = target_tabContent.index() + 1;
        let num_of_tab = parent.find('.tabListsNext:first').children('[data-tabs-target-next]').length;
        let i = 1;
        for (i; i <= num_of_tab; i++) {
            let target_tab = parent.find('.tabListsNext:first').children('[data-tabs-target-next]:nth-child(' + i + ')');
            if (i <= index) {
                target_tab.addClass('active');
            } else {
                target_tab.removeClass('active');
            }
            if (i === index - 1) {
                ttbm_all_content_change(target_tab);
            }
        }
        if (index < 2 && num_of_tab > index) {
            parent.find('.nextTab_next').slideDown('fast');
            parent.find('.nextTab_prev').slideUp('fast');
        } else if (num_of_tab === index) {
            parent.find('.nextTab_next').slideUp('fast');
            parent.find('.nextTab_prev').slideDown('fast');
        } else {
            parent.find('.nextTab_next').slideDown('fast');
            parent.find('.nextTab_prev').slideDown('fast');
        }
        target_tabContent.slideDown(350);
        tabsContent.children('[data-tabs-next].active').slideUp(350).removeClass('active').promise().done(function () {
            target_tabContent.addClass('active').promise().done(function () {
                pageScrollTo(tabsContent);
                parent.height('auto').promise().done(function () {
                    ttbm_loadBgImage();
                    ttbm_sticky_management();
                    dLoaderRemove(parent);
                });
            });
        });
    }
    $(document).on('click', '.ttbm_style .ttbmTabsNext .nextTab_prev_link', function () {
        let parent = $(this).closest('.ttbmTabsNext');
        if (parent.find('[data-tabs-target-next].active').length > 1) {
            parent.find('.nextTab_prev').trigger('click');
        }
    });
    $(document).on('click', '.ttbm_style .ttbmTabsNext .nextTab_next', function () {
        let parent = $(this).closest('.ttbmTabsNext');
        let target = parent.find('.tabListsNext:first');
        let num_of_tab = target.children('[data-tabs-target-next].active').length + 1;
        let targetTab = target.children('[data-tabs-target-next]:nth-child(' + num_of_tab + ')').data('tabs-target-next');
        active_next_tab(parent, targetTab);
    });
    $(document).on('click', '.ttbm_style .ttbmTabsNext .nextTab_prev', function () {
        let parent = $(this).closest('.ttbmTabsNext');
        let target = parent.find('.tabListsNext:first');
        let num_of_tab = target.children('[data-tabs-target-next].active').length - 1;
        let targetTab = target.children('[data-tabs-target-next]:nth-child(' + num_of_tab + ')').data('tabs-target-next');
        active_next_tab(parent, targetTab);
    });
    function ttbm_activate_tab($tab, tabsTarget) {
        let parent = $tab.closest('.ttbmTabs');
        let tabLists = $tab.closest('.tabLists');
        let tabsContent = parent.children('.tabsContent:first');
        if (!tabsContent.length) {
            tabsContent = parent.find('.tabsContent:first');
        }
        let $next = tabsContent.children('[data-tabs="' + tabsTarget + '"]');
        if (!$next.length || ($tab.hasClass('active') && $next.hasClass('active'))) {
            return;
        }

        let tabStorageKey = ttbm_get_tab_storage_key(parent);
        try {
            if (tabStorageKey) {
                localStorage.setItem(tabStorageKey, tabsTarget);
            }
        } catch (e) {
            // localStorage may be unavailable in some environments
        }

        if (parent.hasClass('leftTabs')) {
            if (history.pushState) {
                history.pushState(null, null, tabsTarget);
            } else {
                window.location.hash = tabsTarget;
            }
        }

        tabLists.find('[data-tabs-target].active').removeClass('active');
        $tab.addClass('active');

        tabsContent.children('[data-tabs].active').removeClass('active');
        $next.addClass('active');

        const runPaneInit = function () {
            const initialized = $next.data('ttbm-ui-initialized');
            if (!initialized) {
                ttbm_init_dynamic_ui($next);
                $next.data('ttbm-ui-initialized', 1);
            } else {
                ttbm_init_dynamic_ui($next, { light: true });
            }
            ttbm_loadBgImage($next);
            parent.height('auto');
            jQuery(document).trigger('ttbm_tab_activated', [tabsTarget, $next, $tab]);
        };

        if (window.requestAnimationFrame) {
            requestAnimationFrame(runPaneInit);
        } else {
            setTimeout(runPaneInit, 0);
        }
    }
    $(document).ready(function () {
        $('.ttbm_style .ttbmTabs').each(function () {
            let tabsParent = $(this);
            let tabLists = tabsParent.find('.tabLists:first');
            if (!tabLists.find('[data-tabs-target]').length) {
                return;
            }
            let tabsContent = tabsParent.children('.tabsContent:first');
            if (!tabsContent.length) {
                tabsContent = tabsParent.find('.tabsContent:first');
            }
            let tabStorageKey = ttbm_get_tab_storage_key(tabsParent);
            let savedTab = '';

            // Try to get saved tab from localStorage first (per tab container)
            try {
                if (tabStorageKey) {
                    savedTab = localStorage.getItem(tabStorageKey);
                }
                // Backward compatibility with previous single-key storage (primary sidebar only)
                if (!savedTab && tabsParent.hasClass('leftTabs')) {
                    let postId = ttbm_get_post_id_for_tabs();
                    if (postId && postId !== 'global') {
                        savedTab = localStorage.getItem('ttbm_active_tab_' + postId);
                    }
                }
            } catch (e) {
                savedTab = '';
            }

            // Check URL hash second, only if this tab group contains the hash target
            if (!savedTab && tabsParent.hasClass('leftTabs') && window.location.hash && tabLists.find('[data-tabs-target="' + window.location.hash + '"]').length > 0) {
                savedTab = window.location.hash;
            }

            let targetTab;
            if (savedTab) {
                // Find tab by saved target
                let savedTabElement = tabLists.find('[data-tabs-target="' + savedTab + '"]');
                if (savedTabElement.length > 0) {
                    targetTab = savedTabElement;
                } else {
                    // Fallback to active or first tab
                    let activeTab = tabLists.find('[data-tabs-target].active');
                    targetTab = activeTab.length > 0 ? activeTab : tabLists.find('[data-tabs-target]').first();
                }
            } else {
                let activeTab = tabLists.find('[data-tabs-target].active');
                targetTab = activeTab.length > 0 ? activeTab : tabLists.find('[data-tabs-target]').first();
            }

            if (targetTab && targetTab.length) {
                ttbm_activate_tab(targetTab, targetTab.data('tabs-target'));
            } else if (!tabsContent.children('[data-tabs].active').length) {
                let $firstPane = tabsContent.children('[data-tabs]').first();
                let $firstTab = tabLists.find('[data-tabs-target]').first();
                if ($firstPane.length && $firstTab.length) {
                    tabsContent.children('[data-tabs]').removeClass('active');
                    $firstPane.addClass('active');
                    tabLists.find('[data-tabs-target]').removeClass('active');
                    $firstTab.addClass('active');
                    $firstPane.data('ttbm-ui-initialized', 1);
                }
            }
        });
        $('.ttbm_style .ttbmTabsNext').each(function () {
            let parent = $(this);
            if (parent.find('[data-tabs-target-next].active').length < 1) {
                dLoader(parent);
                let tabLists = parent.find('.tabListsNext:first');
                let targetTab = tabLists.find('[data-tabs-target-next]').first().data('tabs-target-next')
                active_next_tab(parent, targetTab);
            }
        });
    });
    $(document).on('click', '.ttbm_style [data-tabs-target]', function () {
        if ($(this).hasClass('active')) {
            return;
        }
        ttbm_activate_tab($(this), $(this).data('tabs-target'));
    });
}(jQuery));
//======================================================================Collapse=================//
(function ($) {
    "use strict";
    $(document).on('click', '.ttbm_style [data-collapse-target]', function () {
        let currentTarget = $(this);
        let target_id = currentTarget.data('collapse-target');
        let close_id = currentTarget.data('close-target');
        let target = $('[data-collapse="' + target_id + '"]');
        currentTarget.toggleClass('mActive');
        if (target_close(close_id, target_id) && collapse_close_inside(currentTarget) && target_collapse(target, currentTarget)) {
            ttbm_all_content_change(currentTarget);
        }
    });
    $(document).on('change', '.ttbm_style select[data-collapse-target]', function () {
        let currentTarget = $(this);
        let value = currentTarget.val();
        currentTarget.find('option').each(function () {
            if ($(this).attr('data-option-target-multi')) {
                let target_ids = $(this).data('option-target-multi');
                target_ids = target_ids.toString().split(" ");
                target_ids.forEach(function (target_id) {
                    let target = $('[data-collapse="' + target_id + '"]');
                    target.slideUp(350).removeClass('mActive');
                });
            } else {
                let target_id = $(this).data('option-target');
                let target = $('[data-collapse="' + target_id + '"]');
                target.slideUp('fast').removeClass('mActive');
            }
        }).promise().done(function () {
            currentTarget.find('option').each(function () {
                let current_value = $(this).val();
                if (current_value === value) {
                    if ($(this).attr('data-option-target-multi')) {
                        let target_ids = $(this).data('option-target-multi');
                        target_ids = target_ids.toString().split(" ");
                        target_ids.forEach(function (target_id) {
                            let target = $('[data-collapse="' + target_id + '"]');
                            target.slideDown(350).removeClass('mActive');
                        });
                    } else {
                        let target_id = $(this).data('option-target');
                        let target = $('[data-collapse="' + target_id + '"]');
                        target.slideDown(350).removeClass('mActive');
                    }
                }
            });
        });
    });
    function target_close(close_id, target_id) {
        $('body').find('[data-close="' + close_id + '"]:not([data-collapse="' + target_id + '"])').slideUp(250);
        return true;
    }
    function target_collapse(target, $this) {
        if ($this.is('[type="radio"]')) {
            target.slideDown(250);
        } else {
            target.each(function () {
                $(this).slideToggle(250).toggleClass('mActive');
            });
        }
        return true;
    }
    function collapse_close_inside(currentTarget) {
        let parent_target_close = currentTarget.data('collapse-close-inside');
        if (parent_target_close) {
            // The attribute names a selector. $(document).find() only ever reads
            // it as one, where $() would build elements from an HTML string.
            let close_scope;
            try {
                close_scope = $(document).find(String(parent_target_close));
            } catch (error) {
                close_scope = $();
            }
            close_scope.find('[data-collapse]').each(function () {
                if ($(this).hasClass('mActive')) {
                    let collapse_id = $(this).data('collapse');
                    let target_collapse = $('[data-collapse-target="' + collapse_id + '"]');
                    if (collapse_id !== currentTarget.data('collapse-target')) {
                        $(this).slideUp(250).removeClass('mActive');
                        let clsName = target_collapse.data('add-class');
                        if (clsName) {
                            target_collapse.removeClass(clsName);
                        }
                        ttbm_content_text_change(target_collapse);
                        ttbm_content_icon_change(target_collapse);
                    }
                }
            })
        }
        return true;
    }
}(jQuery));
//=====================================================================Group Check box==========//
(function ($) {
    "use strict";
    $(document).on('click', '.ttbm_style .groupCheckBox .customCheckboxLabel', function () {
        let parent = $(this).closest('.groupCheckBox');
        let value = '';
        let separator = ',';
        parent.find(' input[type="checkbox"]').each(function () {
            if ($(this).is(":checked")) {
                let currentValue = $(this).attr('data-checked') || $(this).val();
                value = value + (value ? separator : '') + currentValue;
            }
        }).promise().done(function () {
            parent.find('input[type="hidden"]').val(value).trigger('change');
        });
    });
    // radio
    $(document).on('click', '.ttbm_style [data-radio]', function () {
        if ($(this).closest('.ttbm_select_time_area').length) {
            return;
        }
        // A sold-out time slot stays visible (so the shopper can see it exists)
        // but must not be selectable; themes without the pointer-events rule
        // would otherwise let the click through.
        if ($(this).hasClass('mage_disabled') || $(this).hasClass('is-disabled')) {
            return;
        }
        let $this = $(this);
        let value = $this.attr('data-radio');
        let target = $this.closest('label');
        if (!target.length) {
            target = $this.closest('.ttbm-time-slots__list, .time_select_box');
        }
        if (!target.length) {
            target = $this.parent();
        }
        target.find('.customRadio[data-radio]').removeClass('active');
        $this.addClass('active');
        let input = target.find('[data-radio-value], [name="ttbm_select_time"]').first();
        if (!input.length) {
            input = target.find('input').first();
        }
        if (input.length) {
            input.val(value).trigger('change');
        }
    });
    $(document).on('click', '.ttbm_style .groupRadioBox [data-group-radio]', function () {

        let parent = $(this).closest('.groupRadioBox');
        let $this = $(this);
        if(!$this.hasClass('active')) {
            let target_id = $this.data('collapse-radio');
            //alert(target_id);
            let value = $this.data('group-radio');
            //$('body').find('[data-close="' + close_id + '"]:not([data-collapse="' + target_id + '"])').slideUp(250);
            parent.find('[data-group-radio]').each(function () {
                let close_id = $(this).data('collapse-radio');
                // alert(close_id);
                if (target_id === close_id) {
                    $('body').find('[data-target-radio="' + close_id + '"]').slideDown(250);
                } else {
                    $('body').find('[data-target-radio="' + close_id + '"]').slideUp(250);
                }
            });
            parent.find('[data-group-radio]').each(function () {
                $(this).removeClass('active').find('input').slideUp('fast');
            }).promise().done(function () {
                $this.addClass('active').find('input').slideDown('fast');
                if (parent.find('>input[type="hidden"]').length > 0) {
                    parent.find('>input[type="hidden"]').val(value);
                } else {
                    parent.find('input').val(value);
                }
                if ($this.hasClass('ttbm-date-type-card')) {
                    parent.attr('data-active-type', value);
                }
                if (parent.hasClass('ttbm-radio-group')) {
                    ttbm_load_date_picker(parent.closest('.ttbm_style'));
                }
            });
        }
    });
    //Group radio like checkbox
    $(document).on('click', '.ttbm_style .groupRadioCheck [data-radio-check]', function () {
        //e.stopPropagation();
        let parent = $(this).closest('.groupRadioCheck');
        let $this = $(this);
        if (!$this.hasClass('mpActive')) {
            let value = $this.data('radio-check');
            parent.find('.mpActive[data-radio-check]').each(function () {
                $(this).removeClass('mpActive');
                ttbm_all_content_change($(this));
            }).promise().done(function () {
                $this.addClass('mpActive');
                ttbm_all_content_change($this);
                parent.find('input[type="hidden"]').val(value).trigger('change');
            });
        }
    });
}(jQuery));
//=======================================================validation ==============//
function mp_check_required(input) {
    if (input.val() !== '') {
        input.removeClass('mpRequired');
        return true;
    } else {
        input.addClass('mpRequired');
        return false;
    }
}
(function ($) {
    "use strict";
    $(document).on('keyup change', '.ttbm_style .ttbm_number_validation', function () {
        let n = $(this).val();
        $(this).val(n.replace(/\D/g, ''));
        return true;
    });
    $(document).on('keyup change', '.ttbm_style .ttbm_price_validation', function () {
        let n = $(this).val();
        $(this).val(n.replace(/[^\d.]/g, ''));
        return true;
    });
    $(document).on('keyup change', '.ttbm_style .ttbm_id_validation', function () {
        let n = $(this).val();
        $(this).val(n.replace(/[^\d_a-zA-Z]/g, ''));
        return true;
    });
    $(document).on('keyup change', '.ttbm_style .ttbm_name_validation', function () {
        let n = $(this).val();
        $(this).val(n.replace(/[@%'":;&_]/g, ''));
        return true;
    });
    $(document).on('keyup change', '.ttbm_style [required]', function () {
        mp_check_required($(this));
    });
}(jQuery));
//==========================================================pagination==========//
function ttbm_pagination_page_management(parent, pagination_page, total_item) {
    let per_page_item = parseInt(parent.find('input[name="pagination_per_page"]').val());
    let total_active_page = Math.floor(total_item / per_page_item) + ((total_item % per_page_item) > 0 ? 1 : 0);
    let page_limit_start = (pagination_page > 2) ? (pagination_page - 2) : 0;
    let page_limit_end = (pagination_page > 2) ? (pagination_page + 2) : 4;
    let limit_dif = total_active_page - pagination_page;
    if (total_active_page > 5 && limit_dif < 3) {
        page_limit_start = page_limit_start - ((limit_dif > 1) ? 1 : 2);
    }
    let total_page = parent.find('[data-pagination]').length;
    for (let i = 0; i < total_page; i++) {
        if (i < total_active_page && i >= page_limit_start && i <= page_limit_end) {
            parent.find('[data-pagination="' + i + '"]').slideDown(200);
        } else {
            parent.find('[data-pagination="' + i + '"]').slideUp(200);
        }
    }
    if (pagination_page > 0) {
        parent.find('.page_prev').removeAttr('disabled');
    } else {
        parent.find('.page_prev').prop('disabled', true);
    }
    if (pagination_page > 2 && total_active_page > 5) {
        parent.find('.ellipse_left').slideDown(200);
    } else {
        parent.find('.ellipse_left').slideUp(200);
    }
    if (pagination_page < total_active_page - 3 && total_active_page > 5) {
        parent.find('.ellipse_right').slideDown(200);
    } else {
        parent.find('.ellipse_right').slideUp(200);
    }
    if (pagination_page < total_active_page - 1) {
        parent.find('.page_next').removeAttr('disabled');
    } else {
        parent.find('.page_next').prop('disabled', true);
    }
    return true;
}
(function ($) {
    "use strict";
    $(document).on('click', '.ttbm_style .pagination_area .page_prev', function (e) {
        e.preventDefault();
        let parent = $(this).closest('.pagination_area');
        let page_no = parseInt(parent.find('.active_pagination').data('pagination')) - 1;
        parent.find('[data-pagination="' + page_no + '"]').trigger('click');
    });
    $(document).on('click', '.ttbm_style .pagination_area .page_next', function (e) {
        e.preventDefault();
        let parent = $(this).closest('.pagination_area');
        let page_no = parseInt(parent.find('.active_pagination').data('pagination')) + 1;
        parent.find('[data-pagination="' + page_no + '"]').trigger('click');
    });
    //*************** Pagination Load More ***************//
    $(document).on('click', '.ttbm_style div.ttbm_pagination_main_area  .pagination_load_more', function () {
        let pagination_page = parseInt($(this).attr('data-load-more')) + 1;
        let parent = $(this).closest('div.ttbm_pagination_main_area');
        let per_page_item = parseInt(parent.find('input[name="pagination_per_page"]').val());
        let count = 0;
        let end_item = per_page_item * pagination_page + per_page_item;
        $(this).attr('data-load-more', pagination_page).promise().done(function () {
            parent.find('.ttbm_pagination_item').each(function () {
                if (count < end_item) {
                    $(this).slideDown(250);
                }
                count++;
            });
        }).promise().done(function () {
            lode_more_init(parent);
        }).promise().done(function () {
            ttbm_loadBgImage();
        });
    });
    function lode_more_init(parent) {
        if (parent.find('.ttbm_pagination_item:hidden').length === 0) {
            parent.find('[data-load-more]').attr('disabled', 'disabled');
        } else {
            parent.find('[data-load-more]').removeAttr('disabled');
        }
    }
    function load_more_scroll(parent, pagination_page) {
        let per_page_item = parseInt(parent.find('input[name="pagination_per_page"]').val());
        let start_item = pagination_page > 0 ? pagination_page * per_page_item : 0;
        let target = parent.find('.ttbm_pagination_item:nth-child(' + (start_item + 1) + ')');
        pageScrollTo(target);
    }
}(jQuery));
//==============================================================Modal / Popup==========//
(function ($) {
    "use strict";
    $(document).on('click', '.ttbm_style [data-target-popup]', function () {
        let target = $(this).attr('data-active-popup', '').data('target-popup');
        $('body').addClass('noScroll').find('[data-popup="' + target + '"]').addClass('in').promise().done(function () {
            ttbm_loadBgImage();
            return true;
        });
    });
    $(document).on('click', 'div.ttbm_popup  .popupClose', function () {
        $(this).closest('[data-popup]').removeClass('in');
        $('body').removeClass('noScroll').find('[data-active-popup]').removeAttr('data-active-popup');
        return true;
    });
}(jQuery));
//==============================================================Slider=================//
function ttbm_slider_resize(target) {
    target = target && target.jquery ? target : jQuery(target);
    if (!target.length) {
        return;
    }
    let $super = target.closest('.superSlider');
    // Smart gallery (and similar) use a fixed CSS height — do not overwrite with
    // natural image ratios (that stretches showcase slots and looks empty/broken).
    let fixedHeightGallery = $super.closest('.ttbm_smart_gallery, .ttbm_hero').length > 0
        || $super.hasClass('ttbm-featured-only');

    let all_height = [];
    let totalHeight = 0;
    let imgCount = 0;
    let main_div_width = target.innerWidth();
    let item_count = target.find('.sliderItem').length;
    target.find('[data-bg-image]').each(function () {
        let $bgTarget = jQuery(this);
        let bg_url = ttbm_normalize_bg_url($bgTarget.attr('data-bg-image') || $bgTarget.data('bg-image'));
        let imgWidth = $bgTarget.data('width');
        let imgHeight = $bgTarget.data('height');
        if (imgHeight) {
            all_height.push(imgHeight);
            totalHeight = totalHeight + (imgHeight * main_div_width) / (imgWidth || 1);
        }
        imgCount++;
        if (!fixedHeightGallery && imgCount === item_count) {
            let slider_height_type = $super.find('input[name="slider_height_type"]').val();
            let height_content = item_count > 0 ? totalHeight / imgCount : 0;
            if (slider_height_type === 'min' && all_height.length) {
                height_content = Math.min(...all_height);
                target.find('.sliderItem').css({"min-height": height_content});
                target.find('.sliderItem').css({"max-height": height_content});
            } else if (slider_height_type === 'max' && all_height.length) {
                height_content = Math.max(...all_height);
                target.find('.sliderItem').css({"min-height": height_content});
                target.find('.sliderItem').css({"max-height": height_content});
            } else if (height_content > 0) {
                target.find('.sliderItem').css({"min-height": height_content});
                target.find('.sliderItem').css({"max-height": height_content});
            }
            if (height_content > 0) {
                target.css({"max-height": height_content});
                target.siblings('.sliderShowcase').css({"max-height": height_content});
            }
        }
        if (bg_url) {
            $bgTarget.css({
                'background-image': 'url("' + bg_url + '")',
                'background-size': 'cover',
                'background-position': 'center',
                'background-repeat': 'no-repeat'
            });
            dLoaderRemove($bgTarget);
        }
    });

    // Also warm/apply showcase thumbs (siblings of .sliderAllItem).
    target.siblings('.sliderShowcase').find('[data-bg-image]').each(function () {
        let $bgTarget = jQuery(this);
        let bg_url = ttbm_normalize_bg_url($bgTarget.attr('data-bg-image') || $bgTarget.data('bg-image'));
        if (!bg_url) {
            return;
        }
        $bgTarget.css({
            'background-image': 'url("' + bg_url + '")',
            'background-size': 'cover',
            'background-position': 'center',
            'background-repeat': 'no-repeat'
        });
        dLoaderRemove($bgTarget);
    });

    if (fixedHeightGallery) {
        target.css({"max-height": "", "min-height": ""});
        target.find('.sliderItem').css({"max-height": "", "min-height": ""});
        target.siblings('.sliderShowcase').css({"max-height": "", "min-height": ""});
    }
}
(function ($) {
    "use strict";
    //=================initial call============//
    $('.ttbm_style .superSlider').each(function () {
        sliderItemActive($(this), 1);
    });
    //==============Slider===================//
    $(document).on('click', '.ttbm_style .superSlider [data-slide-target]', function () {
        if (!$(this).hasClass('activeSlide')) {
            let activeItem = $(this).data('slide-target');
            let parent = $(this).closest('.superSlider');
            sliderItemActive(parent, activeItem);
            parent.find('[data-slide-target]').removeClass('activeSlide');
            $(this).addClass('activeSlide');
        }
    });
    $(document).on('click', '.ttbm_style .superSlider .iconIndicator', function () {
        let parent = $(this).closest('.superSlider');
        let activeItem = parseInt(parent.find('.sliderAllItem').first().find('.sliderItem.activeSlide').data('slide-index'));
        if ($(this).hasClass('nextItem')) {
            ++activeItem;
        } else {
            --activeItem;
        }
        sliderItemActive(parent, activeItem);
    });
    function sliderItemActive(parent, activeItem) {
        let itemLength = parent.find('.sliderAllItem').first().find('[data-slide-index]').length;
        let currentItem = getSliderItem(parent, activeItem);
        let activeCurrent = parseInt(parent.find('.sliderAllItem').first().find('.sliderItem.activeSlide').data('slide-index'));
        let i = 1;
        for (i; i <= itemLength; i++) {
            let target = parent.find('.sliderAllItem').first().find('[data-slide-index="' + i + '"]').first();
            if (i < currentItem && currentItem !== 1) {
                sliderClassControl(target, currentItem, activeCurrent, 'prevSlider', 'nextSlider');
            }
            if (i === currentItem) {
                parent.find('.sliderAllItem').first().find('[data-slide-index="' + currentItem + '"]').removeClass('prevSlider nextSlider').addClass('activeSlide');
            }
            if (i > currentItem && currentItem !== itemLength) {
                sliderClassControl(target, currentItem, activeCurrent, 'nextSlider', 'prevSlider');
            }
            if (i === itemLength && itemLength > 1) {
                if (currentItem === 1) {
                    target = parent.find('.sliderAllItem').first().find('[data-slide-index="' + itemLength + '"]');
                    sliderClassControl(target, currentItem, activeCurrent, 'prevSlider', 'nextSlider');
                }
                if (currentItem === itemLength) {
                    target = parent.find('.sliderAllItem').first().find('[data-slide-index="1"]');
                    sliderClassControl(target, currentItem, activeCurrent, 'nextSlider', 'prevSlider');
                }
            }
        }
    }
    function sliderClassControl(target, currentItem, activeCurrent, add_class, remove_class) {
        if (target.hasClass('activeSlide')) {
            if (currentItem > activeCurrent) {
                target.removeClass('activeSlide').addClass(add_class);
            } else {
                target.removeClass('activeSlide').removeClass(remove_class).addClass(add_class);
            }
        } else if (target.hasClass(remove_class)) {
            target.removeClass(remove_class).delay(600).addClass(add_class);
        } else {
            if (!target.hasClass(add_class)) {
                target.addClass(add_class);
            }
        }
    }
    function getSliderItem(parent, activeItem) {
        let itemLength = parent.find('.sliderAllItem').first().find('[data-slide-index]').length;
        activeItem = activeItem < 1 ? itemLength : activeItem;
        activeItem = activeItem > itemLength ? 1 : activeItem;
        return activeItem;
    }
    //popup
    $(document).on('click', '.ttbm_style .superSlider [data-target-popup]', function () {
        let target = $(this).data('target-popup');
        let activeItem = $(this).data('slide-index');
        $('body').addClass('noScroll').find('[data-popup="' + target + '"]').addClass('in').promise().done(function () {
            sliderItemActive($(this), activeItem);
            ttbm_loadBgImage();
        });
    });
    $(document).on('click', '.ttbm_style .superSlider .popupClose', function () {
        $(this).closest('[data-popup]').removeClass('in');
        $('body').removeClass('noScroll');
    });
}(jQuery));
//======================================================================Outer Close==========//
(function ($) {
    "use strict";
    $(document).click(function (e) {
        let target = $(e.target);
        let popup = target.closest('[data-popup]');
        if (popup.length > 0) {
            let hLength = target.closest('.popupHeader').length;
            let bLength = target.closest('.popupBody').length;
            let fLength = target.closest('.popupFooter').length;
            if (hLength === 0 && bLength === 0 && fLength === 0) {
                popup.find('.popupClose').trigger('click');
            }
        }
        let ttbm_input_select_list = target.closest('.ttbm_input_select');
        if (ttbm_input_select_list.length === 0) {
            $('body').find('.ttbm_input_select_list').slideUp(250);
        }
    });
}(jQuery));
//==== Live search icon======
const searchInputIcon = document.getElementById('searchInputIcon');
if (searchInputIcon) {
    searchInputIcon.addEventListener('input', function () {
        const filter = this.value.toLowerCase();
        const items = document.querySelectorAll('.popupTabItem .itemIconArea .iconItem');
        items.forEach(item => {
            const text = item.getAttribute('title')?.toLowerCase() || '';
            item.style.display = text.includes(filter) ? '' : 'none';
        });
    });
}
