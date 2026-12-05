/* Localised UI strings (see TTBM_Dependencies::frontend_i18n()). Falls back to
   the English literal when the handle carrying ttbm_i18n is not on the page. */
window.ttbmT = window.ttbmT || function (key, fallback) {
	return (typeof ttbm_i18n !== 'undefined' && ttbm_i18n[key]) ? ttbm_i18n[key] : fallback;
};

function ttbm_sync_time_slot_selection(parent) {
    parent = parent && parent.jquery ? parent : jQuery(parent);
    if (!parent || parent.length < 1) {
        return;
    }
    let timeArea = parent.find('.ttbm_select_time_area').first();
    if (timeArea.length < 1) {
        return;
    }
    let timeInput = timeArea.find('[name="ttbm_select_time"], [data-radio-value]').first();
    let selectedTime = timeInput.length ? timeInput.val() : '';
    if (!selectedTime) {
        selectedTime = parent.data('ttbmSelectedTime') || '';
        if (selectedTime && timeInput.length) {
            timeInput.val(selectedTime);
        }
    } else {
        parent.data('ttbmSelectedTime', selectedTime);
    }
    if (!selectedTime) {
        timeArea.find('.customRadio[data-radio].active').removeClass('active');
        return;
    }
    timeArea.find('.customRadio[data-radio]').each(function () {
        jQuery(this).toggleClass('active', jQuery(this).attr('data-radio') === selectedTime);
    });
    timeArea.find('select[name="ttbm_select_time"]').val(selectedTime);
}
function get_ttbm_ticket(current, date = '') {
    let parent = current.closest('.ttbm_registration_area');
    let tour_id = parent.find('[name="ttbm_id"]').val();
    let tour_date = date ? date : parent.find('[name="ttbm_date"]').val();
    let repeat_target = parent.find('[name="ttbm_date"]');
    let tour_time = '';
    if (repeat_target.length > 0) {
        tour_time = parent.find('[name="ttbm_select_time"]').val();
        tour_date = tour_time ? tour_time : repeat_target.val();
    }
    let target = parent.find('.ttbm_booking_panel').first();
    let currentRequest = parent.data('ttbmTicketRequest');
    if (currentRequest && currentRequest.readyState !== 4) {
        currentRequest.abort();
    }
    let requestToken = Date.now().toString() + Math.random().toString(36).slice(2);
    parent.data('ttbmTicketRequestToken', requestToken);
    let ajaxRequest = jQuery.ajax({
        type: 'POST',
        url: ttbm_ajax_url,
        data: {
            "action": "get_ttbm_ticket",
            "tour_id": tour_id,
            "tour_date": tour_date,
            nonce: ttbm_ajax.nonce
        },
        beforeSend: function () {
            simpleSpinnerRemove(parent);
            let selectedTime = parent.find('.ttbm_select_time_area [name="ttbm_select_time"], .ttbm_select_time_area [data-radio-value]').first().val();
            if (selectedTime) {
                parent.data('ttbmSelectedTime', selectedTime);
            }
            parent.data('ttbmTicketLoading', true);
            target.empty().show().addClass('ttbm-ticket-loading');
            placeholderLoader(parent);
        },
        success: function (data) {
            if (parent.data('ttbmTicketRequestToken') !== requestToken) {
                return;
            }
            target.removeClass('ttbm-ticket-loading');
            target.html(data).slideDown('fast').promise().done(function () {
                ttbm_price_calculation(parent);
                placeholderLoaderRemove(parent);
                simpleSpinnerRemove(parent);
                ttbm_sync_available_seat(parent);
                ttbm_sync_time_slot_selection(parent);
                parent.trigger('ttbm:ticket-refreshed');
            });
        },
        error: function (xhr, textStatus) {
            if (textStatus === 'abort') {
                return;
            }
            target.removeClass('ttbm-ticket-loading');
            placeholderLoaderRemove(parent);
            simpleSpinnerRemove(parent);
            ttbm_sync_time_slot_selection(parent);
        },
        complete: function () {
            if (parent.data('ttbmTicketRequestToken') === requestToken) {
                parent.removeData('ttbmTicketRequestToken');
                parent.removeData('ttbmTicketLoading');
            }
            if (parent.data('ttbmTicketRequest') === ajaxRequest) {
                parent.removeData('ttbmTicketRequest');
            }
        }
    });
    parent.data('ttbmTicketRequest', ajaxRequest);
}
// The page renders slots only for the first available date; fetch the picked day's own
// slots (weekday-specific, else Default). Pro does the same in ttbm_registration_pro.js.
function ttbm_refresh_time_slots(parent, tour_date) {
    let time_slot = parent.find('.ttbm_select_time_area');
    // A remembered selection carries the previous date in its value.
    parent.removeData('ttbmSelectedTime');
    let pending = parent.data('ttbmSlotRequest');
    if (pending && pending.readyState !== 4) {
        pending.abort();
    }
    time_slot.find('[name="ttbm_select_time"]').prop('disabled', true);
    let request = jQuery.ajax({
        type: 'POST',
        url: ttbm_ajax_url,
        data: {
            "action": "ttbm_get_time_slots",
            "tour_id": parent.find('[name="ttbm_id"]').val(),
            "tour_date": tour_date,
            nonce: ttbm_ajax.nonce
        },
        success: function (data) {
            time_slot.html(data);
            let slot_controls = time_slot.find('[name="ttbm_select_time"], .customRadio[data-radio], [data-radio-value]');
            parent.find('.ttbm_booking_panel').show();
            // No slot on that day: nothing to wait for, load the date's tickets directly.
            if (slot_controls.length < 1) {
                time_slot.hide();
                get_ttbm_ticket(parent.find('[name="ttbm_date"]').first());
                return;
            }
            // Pick the first bookable slot for the visitor (they can change it) so the
            // tickets appear straight away, without a click on Check Availability.
            time_slot.slideDown();
            let time_input = time_slot.find('[name="ttbm_select_time"]').first();
            if (time_input.is('select')) {
                let first_time = time_input.find('option[value!=""]:not(:disabled)').first().val();
                if (first_time) {
                    time_input.val(first_time).trigger('change');
                }
            } else {
                let first_slot = time_slot.find('.customRadio[data-radio]').not('.mage_disabled, .is-disabled').first();
                if (first_slot.length) {
                    first_slot.trigger('click');
                }
            }
        },
        error: function (xhr, textStatus) {
            if (textStatus !== 'abort') {
                time_slot.find('[name="ttbm_select_time"]').prop('disabled', false);
            }
        }
    });
    parent.data('ttbmSlotRequest', request);
}
function ttbm_toggle_book_now_by_date(parent) {
    if (!parent || parent.length < 1) {
        return;
    }
    let dateTarget = parent.find('[name="ttbm_date"]').first();
    if (dateTarget.length < 1) {
        return;
    }
    // The picked date, or the start date the ticket form was already loaded for
    // (tickets can be shown for the first available date before anything is clicked).
    let hasDate = !!dateTarget.val() || parent.find('input[name="ttbm_start_date"]').filter(function () {
        return !!jQuery(this).val();
    }).length > 0;
    // Ticket-based forms also need at least one ticket picked; forms without ticket
    // quantity inputs (hotel, particular items) keep the date-only rule.
    let ticketInputs = parent.find('input[name^="ticket_qty"]');
    let hasQty = true;
    if (ticketInputs.length > 0) {
        let qty = 0;
        ticketInputs.each(function () {
            qty += parseInt(jQuery(this).val(), 10) || 0;
        });
        hasQty = qty > 0;
    }
    let ready = hasDate && hasQty;
    parent.find('.ttbm_book_now').each(function () {
        jQuery(this)
            .prop('disabled', !ready)
            .toggleClass('mpDisabled', !ready)
            .attr('aria-disabled', !ready ? 'true' : 'false');
    });
}
function ttbm_sync_available_seat(parent) {
    let totalAvailable = parseInt(parent.find('#ttbm_total_available').first().text(), 10);
    if (isNaN(totalAvailable)) {
        return;
    }
    let detailsPage = parent.closest('.ttbm_details_page');
    if (detailsPage.length > 0) {
        detailsPage.find('.ttbm_available_seat_area .ttbm_available_seat').first().text(totalAvailable);
    } else {
        jQuery('.ttbm_available_seat_area .ttbm_available_seat').first().text(totalAvailable);
    }
}
function get_ttbm_sold_ticket(parent, tour_id, tour_date) {
    let target = jQuery('.ttbm_available_seat_area');
    jQuery.ajax({
        type: 'POST',
        url: ttbm_ajax_url,
        data: {
            "action": "get_ttbm_sold_ticket",
            "tour_id": tour_id,
            "tour_date": tour_date,
            nonce: ttbm_ajax.nonce
        },
        beforeSend: function () {
            dLoader_xs(target);
        },
        success: function (data) {
            target.find('.ttbm_available_seat').html(data);
            dLoaderRemove(target);
        }
    });
}
(function ($) {
    "use strict";
    $(document).ready(function () {
        $('.ttbm_registration_area').each(function () {
            ttbm_toggle_book_now_by_date($(this));
        });
    });
    $(document).on('change', '.ttbm_registration_area [name="ttbm_date"]', function () {
        let parent = $(this).closest('.ttbm_registration_area');
        if (parent.data('ttbmTicketLoading')) {
            return;
        }

        // Clear Validation Error
        let date_input = parent.find('#ttbm_select_date');
        date_input.css('border', '');
        parent.find('.ttbm-date-error').remove();

        let time_slot = parent.find('.ttbm_select_time_area');
        parent.find('.ttbm_booking_panel').html('');
        // The page only rendered the first available date's slots: fetch the picked day's,
        // then auto-pick the first one (or load tickets directly if the day has none).
        if (time_slot.length > 0 && typeof ttbm_ajax_url_pro === 'undefined') {
            placeholderLoaderRemove(parent);
            ttbm_toggle_book_now_by_date(parent);
            ttbm_refresh_time_slots(parent, $(this).val());
            return true;
        }
        // Pro (slots reloaded per date): wait for a slot (or Check Availability) before loading tickets.
        if (time_slot.length > 0) {
            placeholderLoaderRemove(parent);
            time_slot.slideDown();
            parent.find('.ttbm_booking_panel').hide();
            ttbm_toggle_book_now_by_date(parent);
            return true;
        }
        get_ttbm_ticket($(this));
        ttbm_toggle_book_now_by_date(parent);
    });
    // Re-check Book now whenever a ticket quantity changes (typing, +/- buttons). Done here, after the
    // quantity scripts have run, so it works without depending on the price script being up to date.
    $(document).on('input change keyup click', '.ttbm_registration_area .qtyIncDec, .ttbm_registration_area input[name^="ticket_qty"]', function () {
        let area = $(this).closest('.ttbm_registration_area');
        setTimeout(function () { ttbm_toggle_book_now_by_date(area); }, 0);
        setTimeout(function () { ttbm_toggle_book_now_by_date(area); }, 150);
    });
    $(document).on('ttbm:ticket-refreshed', '.ttbm_registration_area', function () {
        ttbm_toggle_book_now_by_date($(this));
    });

    // Clear time validation error; ensure hidden input syncs when markup has no label wrapper.
    $(document).on('click', '.ttbm_select_time_area .customRadio[data-radio]', function (e) {
        e.stopImmediatePropagation();
        let $slot = $(this);
        // Sold-out slots (time-wise stock) render disabled: keep them visible but inert.
        if ($slot.hasClass('mage_disabled') || $slot.hasClass('is-disabled')) {
            return;
        }
        let timeArea = $slot.closest('.ttbm_select_time_area');
        let regArea = timeArea.closest('.ttbm_registration_area');
        timeArea.css('border', '');
        timeArea.find('.ttbm-time-error').remove();

        let value = $slot.attr('data-radio');
        let timeInput = timeArea.find('[name="ttbm_select_time"], [data-radio-value]').first();
        if (!timeInput.length) {
            timeInput = regArea.find('[name="ttbm_select_time"]').first();
        }
        timeArea.find('.customRadio[data-radio]').removeClass('active');
        $slot.addClass('active');
        if (!timeInput.length || !value) {
            return;
        }
        regArea.data('ttbmSelectedTime', value);
        if (timeInput.val() !== value) {
            timeInput.val(value).trigger('change');
        }
    });
    // Load tickets on time selection (Pro handles this when ttbm_ajax_url_pro is present).
    $(document).on('change', '.ttbm_registration_area [name="ttbm_select_time"]', function () {
        if (typeof ttbm_ajax_url_pro !== 'undefined') {
            return;
        }
        let parent = $(this).closest('.ttbm_registration_area');
        if (!parent.find('.ttbm_select_time_area').length) {
            return;
        }
        parent.find('.ttbm_check_ability').slideUp('fast');
        parent.find('.ttbm_booking_panel').show();
        get_ttbm_ticket($(this));
    });

    $(document).on('click', '.get_particular_ticket', function () {
        let current = $(this).closest('.particular_date_area');
        let parent = $(this).closest('.ttbm_registration_area');
        let tour_date = current.find('[name="ttbm_particular_date"]').val();
        let target = current.find('.ttbm_booking_panel');
        let tour_id = parent.find('[name="ttbm_id"]').val();
        let target_form = target.find('.mp_tour_ticket_form');
        if (target_form.length < 1) {
            $('#particular_item_area').find('.ttbm_booking_panel').slideUp('fast');
            jQuery.ajax({
                type: 'POST',
                url: ttbm_ajax_url,
                data: {
                    "action": "get_ttbm_ticket",
                    "tour_id": tour_id,
                    "tour_date": tour_date,
                    nonce: ttbm_ajax.nonce
                },
                beforeSend: function () {
                    target.slideDown('fast');
                    simpleSpinner(target);
                },
                success: function (data) {
                    target.html(data).promise().done(function () {
                        ttbm_price_calculation(target);
                        ttbm_sync_available_seat(parent);
                    });
                }
            });
        } else {
            ttbm_sync_available_seat(parent);
            if (target.is(':visible')) {
                target.slideUp('fast');
            } else {
                $('#particular_item_area').find('.ttbm_booking_panel').slideUp('fast');
                target.slideDown('fast');
            }
        }
    });
    $(document).on("click", ".ttbm_registration_area .ttbm_check_ability", function () {
        if ($(this).is('.ttbm_hotel_check_availability, .ttbm_hotel_room_check_availability')) {
            return;
        }
        let parent = $(this).closest('.ttbm_registration_area');
        let date_target = parent.find('[name="ttbm_date"]').first();
        let has_date_field = date_target.length > 0;
        let date_val = has_date_field ? date_target.val() : '';
        let time_slot = parent.find('.ttbm_select_time_area');
        let date_input = parent.find('#ttbm_select_date');
        let date_field = date_input.length > 0 ? date_input : date_target;

        // Validation: Date is required
        if (has_date_field && !date_val) {
            // alert('Please Select Date');
            date_field.css('border', '1px solid red');
            if (parent.find('.ttbm-date-error').length === 0) {
                date_field.after('<span class="ttbm-date-error" style="color:red; font-size:12px; display:block; margin-top:5px;">' + ttbmT('select_date', 'Please Select Date') + '</span>');
            }
            date_field.trigger('focus');
            return;
        } else if (has_date_field) {
            date_field.css('border', '');
            parent.find('.ttbm-date-error').remove();
        }

        if (time_slot.length > 0) {
            if (parent.find('[name="ttbm_select_time"]').val()) {
                parent.find('.ttbm_booking_panel').show();
                get_ttbm_ticket($(this));
            } else if (parent.find('[name="ttbm_select_time"]').length > 0) {
                // alert('Please Select Time');
                time_slot.css('border', '1px solid red');
                time_slot.css('padding', '10px');
                time_slot.css('border-radius', '5px');
                if (time_slot.find('.ttbm-time-error').length === 0) {
                    time_slot.append('<span class="ttbm-time-error" style="color:red; font-size:12px; display:block; margin-top:5px; width:100%;">' + ttbmT('select_time', 'Please Select Time') + '</span>');
                }
            } else {
                // Should not happen if time_slot exists but inputs are missing
                get_ttbm_ticket($(this));
            }
        } else {
            get_ttbm_ticket($(this));
        }
    });
    /*$(document).on('click', 'div.ttbm_popup  .popupClose', function () {
        $(this).closest('[data-popup]').removeClass('in');
        $('body').removeClass('noScroll').find('[data-active-popup]').removeAttr('data-active-popup');
        return true;
    });*/
    $(document).on('click', 'div.ttbm_popup  .popupCloseBtn', function () {
        $(this).closest('[data-popup]').removeClass('in');
        $('body').removeClass('noScroll').find('[data-active-popup]').removeAttr('data-active-popup');
        return true;
    });
    function ttbm_load_popup_or_inline_ticket(trigger) {
        let parent = trigger.closest('.ttbm_registration_area');
        let date_target = parent.find('[name="ttbm_date"]').first();
        let has_date_field = date_target.length > 0;
        let date_val = has_date_field ? date_target.val() : '';
        let time_slot = parent.find('.ttbm_select_time_area');
        let date_input = parent.find('#ttbm_select_date');
        let date_field = date_input.length > 0 ? date_input : date_target;
        let inline_panel = parent.hasClass('ttbm_smart_inline_booking');

        if (has_date_field && !date_val) {
            date_field.css('border', '1px solid red');
            if (parent.find('.ttbm-date-error').length === 0) {
                date_field.after('<span class="ttbm-date-error" style="color:red; font-size:12px; display:block; margin-top:5px;">' + ttbmT('select_date', 'Please Select Date') + '</span>');
            }
            date_field.trigger('focus');
            return;
        } else if (has_date_field) {
            date_field.css('border', '');
            parent.find('.ttbm-date-error').remove();
        }

        if (time_slot.length > 0) {
            if (parent.find('[name="ttbm_select_time"]').val()) {
                if (!inline_panel) {
                    parent.find('.registration_popup').trigger('click');
                } else {
                    parent.find('.ttbm_booking_panel').show();
                }
                get_ttbm_ticket(trigger);
            } else if (parent.find('[name="ttbm_select_time"]').length > 0) {
                time_slot.css('border', '1px solid red');
                time_slot.css('padding', '10px');
                time_slot.css('border-radius', '5px');
                if (time_slot.find('.ttbm-time-error').length === 0) {
                    time_slot.append('<span class="ttbm-time-error" style="color:red; font-size:12px; display:block; margin-top:5px; width:100%;">' + ttbmT('select_time', 'Please Select Time') + '</span>');
                }
            } else {
                parent.find('#ttbm_select_date').trigger('focus');
            }
        } else {
            if (!inline_panel) {
                parent.find('.registration_popup').trigger('click');
            } else {
                parent.find('.ttbm_booking_panel').show();
            }
            let selected_date = has_date_field ? date_target.val() : '';
            if (!has_date_field || selected_date) {
                get_ttbm_ticket(trigger);
            }
        }
    }
    $(document).on("click", ".ttbm_registration_area .ttbm_load_popup_reg", function () {
        ttbm_load_popup_or_inline_ticket($(this));
    });
    $(document).on('change', '.ttbm_registration_area [name="ttbm_tour_hotel_list"]', function () {
        let parent = $(this).closest('.ttbm_registration_area');
        let availability = parent.find('.ttbm_check_ability');
        if (availability.length < 1) {
            get_ttbm_ticket($(this));
        }
    });
    $(document).on('click', '.ttbm_short_list_more', function () {
        let parent = $(this).closest('.item_section');
        let target = parent.find('.small_box.dNone');
        if (target.is(':visible')) {
            target.slideUp(250);
        } else {
            target.slideDown(250);
        }
    });
    function ttbmHotelDateRangeAjaxValue(input) {
        const $input = $(input);
        const checkin = $input.attr('data-checkin');
        const checkout = $input.attr('data-checkout');
        if (checkin && checkout) {
            return String(checkin).replace(/-/g, '/') + '    -    ' + String(checkout).replace(/-/g, '/');
        }
        return $input.val() || '';
    }
    function ttbmResolveHotelDateRangeInput($scope) {
        if ($scope && $scope.is('input.ttbm_hotel_date_input[name="ttbm_hotel_date_range"]')) {
            return $scope;
        }
        if ($scope && $scope.length) {
            const scoped = $scope.find('input.ttbm_hotel_date_input[name="ttbm_hotel_date_range"]').first();
            if (scoped.length) {
                return scoped;
            }
        }
        return $('input.ttbm_hotel_date_input[name="ttbm_hotel_date_range"]').first();
    }
    function ttbmResolveHotelArea($input) {
        const $section = $input.closest('.ttbm_booking_section, .particular_date_area');
        if ($section.length) {
            const $scoped = $section.find('.ttbm_hotel_area').first();
            if ($scoped.length) {
                return $scoped;
            }
        }
        return $('.ttbm_hotel_area').first();
    }
    function ttbmUpdateHotelCardDateDisplay($dateInput, $hotelArea) {
        var checkin  = $dateInput.attr('data-checkin');
        var checkout = $dateInput.attr('data-checkout');
        if (!checkin || !checkout || typeof moment === 'undefined') { return; }
        var fmt   = $dateInput.attr('data-display-format') || 'MMMM D, YYYY';
        var start = moment(checkin, 'YYYY-MM-DD');
        var end   = moment(checkout, 'YYYY-MM-DD');
        if (!start.isValid() || !end.isValid()) { return; }
        var label = start.format(fmt) + ' – ' + end.format(fmt);
        var nightCount = Math.max(1, end.clone().startOf('day').diff(start.clone().startOf('day'), 'days'));
        var $area = ($hotelArea && $hotelArea.length) ? $hotelArea : ttbmResolveHotelArea($dateInput);
        $area.find('.ttbm_hdc_date_range_display').text(label).show();
        $area.find('.ttbm_hdc_stay_summary').each(function () {
            var template = nightCount === 1
                ? $(this).attr('data-summary-singular')
                : $(this).attr('data-summary-plural');
            if (template) {
                $(this).text(template.replace('%d', nightCount));
            }
        });
    }
    function ttbmShowHotelAreaForDates($input) {
        const $dateInput = $input && $input.length ? $input : ttbmResolveHotelDateRangeInput();
        const date_range = ttbmHotelDateRangeAjaxValue($dateInput);
        const $hotelArea = ttbmResolveHotelArea($dateInput);
        if (!date_range) {
            $hotelArea.slideUp('fast');
            $dateInput.trigger('focus');
            return false;
        }
        $hotelArea.removeClass('dNone').slideDown('fast');
        $hotelArea.find('.ttbm_booking_panel').slideUp('fast').html('');
        ttbm_loadBgImage();
        ttbmUpdateHotelCardDateDisplay($dateInput, $hotelArea);
        return true;
    }
    function ttbmInitHotelDateRangePicker(context) {
        if (typeof moment === 'undefined' || typeof $.fn.daterangepicker !== 'function') {
            return;
        }
        const $root = context ? $(context) : $(document);
        $root.find('input.ttbm_hotel_date_input[name="ttbm_hotel_date_range"]').each(function () {
            const $input = $(this);
            if ($input.data('ttbm-hotel-drp-init')) {
                return;
            }
            const displayFormat = $input.attr('data-display-format') || 'YYYY/MM/DD';
            const pickerFormat = 'YYYY/MM/DD';
            const separator = '    -    ';
            const checkin = $input.attr('data-checkin');
            const checkout = $input.attr('data-checkout');
            const pickerOptions = {
                // Explicit markup and container, so neither can come from the element's data-* attributes.
                template: $.fn.daterangepicker.defaultTemplate,
                autoUpdateInput: false,
                minDate: moment().startOf('day'),
                autoApply: true,
                opens: 'left',
                drops: 'down',
                parentEl: 'body',
                locale: {
                    format: pickerFormat,
                    separator: separator
                }
            };
            if (checkin && moment(checkin, 'YYYY-MM-DD', true).isValid()) {
                pickerOptions.startDate = moment(checkin, 'YYYY-MM-DD');
            }
            if (checkout && moment(checkout, 'YYYY-MM-DD', true).isValid()) {
                pickerOptions.endDate = moment(checkout, 'YYYY-MM-DD');
            }
            $input.daterangepicker(pickerOptions);
            const drpInstance = $input.data('daterangepicker');
            if (drpInstance && drpInstance.container) {
                drpInstance.container.addClass('ttbm-hotel-daterange');
            }
            $input
                .on('show.daterangepicker', function (ev, picker) {
                    picker.container.addClass('ttbm-hotel-daterange');
                })
                .on('apply.daterangepicker', function (ev, picker) {
                let formattedStart = picker.startDate.format(displayFormat);
                let formattedEnd = picker.endDate.format(displayFormat);
                if (formattedStart === 'Invalid date' || formattedEnd === 'Invalid date') {
                    formattedStart = picker.startDate.format(pickerFormat);
                    formattedEnd = picker.endDate.format(pickerFormat);
                }
                $(this).val(formattedStart + separator + formattedEnd);
                $(this).attr('data-checkin', picker.startDate.format('YYYY-MM-DD'));
                $(this).attr('data-checkout', picker.endDate.format('YYYY-MM-DD'));
                ttbmShowHotelAreaForDates($(this));
            }).on('cancel.daterangepicker', function () {
                $(this).val('');
                $(this).removeAttr('data-checkin data-checkout');
            });
            $input.data('ttbm-hotel-drp-init', true);
        });
    }
    $(document).ready(function () {
        ttbmInitHotelDateRangePicker();
        $('input.ttbm_hotel_date_input[name="ttbm_hotel_date_range"]').each(function () {
            if ($(this).attr('data-checkin') && $(this).attr('data-checkout')) {
                ttbmShowHotelAreaForDates($(this));
            }
        });
    });
    $(document).on('click', '[data-ttbm-book-now]', function () {
        setTimeout(function () {
            ttbmInitHotelDateRangePicker('#ttbm_booking_section');
            const $input = $('#ttbm_booking_section').find('input.ttbm_hotel_date_input[name="ttbm_hotel_date_range"]').first();
            if ($input.length && $input.attr('data-checkin') && $input.attr('data-checkout')) {
                ttbmShowHotelAreaForDates($input);
            }
        }, 50);
    });
    $(document).on('click', '.ttbm_booking_section--hotel .ttbm_hotel_date_input_wrap', function (e) {
        const $input = $(this).find('.ttbm_hotel_date_input');
        if (!$input.length) {
            return;
        }
        if (!$input.data('ttbm-hotel-drp-init')) {
            ttbmInitHotelDateRangePicker($(this).closest('.ttbm_booking_section'));
        }
        const picker = $input.data('daterangepicker');
        if (picker) {
            e.preventDefault();
            $input.trigger('click.daterangepicker');
        }
    });
    $(document).on('click', '.ttbm_hotel_check_availability', function () {
        const target = ttbmResolveHotelDateRangeInput($(this).closest('.ttbm_booking_section, .ttbm_hotel_booking_toolbar, .ttbm_date_time_select'));
        ttbmShowHotelAreaForDates(target);
    });
    $(document).on('click', '.ttbm_hotel_open_room_list', function () {
        let current = $(this).closest('.ttbm_hotel_item');
        let tour_id = current.find('[name="ttbm_id"]').val();
        let hotel_id = current.find('[name="ttbm_hotel_id"]').val();
        let dateScope = current.closest('#ttbm_booking_section, .ttbm_booking_section, .particular_date_area');
        let $dateInput = ttbmResolveHotelDateRangeInput(dateScope.length ? dateScope : null);
        let date_range = ttbmHotelDateRangeAjaxValue($dateInput);
        let target = current.find('.ttbm_booking_panel');
        let target_form = target.find('.mp_tour_ticket_form');
        if (date_range) {
            if (target_form.length < 1) {
                $('.ttbm_hotel_area').find('.ttbm_booking_panel').slideUp('fast');
                jQuery.ajax({
                    type: 'POST',
                    url: ttbm_ajax_url,
                    data: {
                        "action": "get_ttbm_hotel_room_list",
                        "tour_id": tour_id,
                        "hotel_id": hotel_id,
                        "date_range": date_range,
                        nonce: ttbm_ajax.nonce
                    },
                    beforeSend: function () {
                        target.slideDown('fast');
                        simpleSpinner(target);
                    },
                    success: function (data) {
                        target.html(data).promise().done(function () {
                            ttbm_price_calculation(target);
                        });
                    }
                });
            } else {
                if (target.is(':visible')) {
                    target.slideUp('fast');
                } else {
                    $('.ttbm_hotel_area').find('.ttbm_booking_panel').slideUp('fast');
                    target.slideDown('fast');
                }
            }
        }
    });
    $(document).on('click', '.get_particular_hotel', function () {
        let parent = $(this).closest('.particular_date_area');
        parent.find('.ttbm_hotel_area').slideToggle(250);
        ttbm_loadBgImage();
    });
    $(document).on('click', '.ttbm_go_particular_booking', function () {
        pageScrollTo($('#particular_item_area'));
    });
    //=== sidebar modal========
    $(document).on('click', '[data-ttbm-modal]', function (e) {
        const modalTarget = $(this).data('ttbm-modal');
        $(`[data-ttbm-modal-target="${modalTarget}"]`).addClass('open');
    });
    $(document).on('click', '[data-ttbm-modal-target] .ttbm-modal-close', function (e) {
        $(this).closest('[data-ttbm-modal-target]').removeClass('open');
    });

    // === frontend filter modal========

    jQuery(document).ready(function ($) {
        // =========================================================
        // View Switcher (Grid / List)
        // =========================================================
        // Ensure default mode class exists so CSS can distinguish layouts.
        // A "modern" wrapper is the server-rendered list layout ([travel-list], search
        // results); tagging it grid let the grid-only rules hide its descriptions.
        $('.all_filter_item .flexWrap').each(function () {
            var $wrap = $(this);
            if (!$wrap.hasClass('ttbm-list-mode') && !$wrap.hasClass('ttbm-grid-mode')) {
                $wrap.addClass($wrap.hasClass('modern') ? 'ttbm-list-mode' : 'ttbm-grid-mode');
            }
        });

        $(document).on('click', '.ttbm_grid_view', function () {

            $('.ttbm-view-btn').removeClass('ttbm-view-active').attr('aria-pressed', 'false');
            $(this).addClass('ttbm-view-active').attr('aria-pressed', 'true');

            $('.all_filter_item .flexWrap')
                .removeClass('ttbm-list-mode')
                .addClass('ttbm-grid-mode');

            $('.all_filter_item .filter_item')
                .removeClass('list_1')
                .addClass('grid_'.concat(window.ttbm_column || '3'));
        });

        $(document).on('click', '.ttbm_list_view', function () {

            $('.ttbm-view-btn').removeClass('ttbm-view-active').attr('aria-pressed', 'false');
            $(this).addClass('ttbm-view-active').attr('aria-pressed', 'true');

            $('.all_filter_item .flexWrap')
                .removeClass('ttbm-grid-mode')
                .addClass('ttbm-list-mode');

            $('.all_filter_item .filter_item')
                .removeClass(function (index, className) {
                    return (className.match(/(^|\s)grid_\S+/g) || []).join(' ');
                })
                .addClass('list_1');
        });

        // =========================================================
        // Sort Tours
        // =========================================================
        // =========================================================
// Sort Tours
// =========================================================
$(document).on('change', '.ttbm-sort-select', function () {

    let sortValue = $(this).val();

    let container = $('.all_filter_item .flexWrap');

    let items = container.children('.filter_item').get();

    items.sort(function (a, b) {

        let priceA = parseFloat($(a).data('price')) || 0;
        let priceB = parseFloat($(b).data('price')) || 0;

        let titleA = ($(a).data('title') || '').toString().toLowerCase();
        let titleB = ($(b).data('title') || '').toString().toLowerCase();

        let dateA = new Date($(a).data('date')).getTime() || 0;
        let dateB = new Date($(b).data('date')).getTime() || 0;

        let ratingA = parseFloat($(a).data('rating')) || 0;
        let ratingB = parseFloat($(b).data('rating')) || 0;

        let durationA = parseFloat($(a).data('duration')) || 0;
        let durationB = parseFloat($(b).data('duration')) || 0;

        switch (sortValue) {

            case 'price_asc':
                return priceA - priceB;

            case 'price_desc':
                return priceB - priceA;

            case 'rating_desc':
                return ratingB - ratingA;

            case 'duration_asc':
                return durationA - durationB;

            case 'title_asc':
                return titleA.localeCompare(titleB);

            case 'date_desc':
                return dateB - dateA;

            default:
                return 0;
        }
    });

    $.each(items, function (index, item) {
        container.append(item);
    });

});

        // =========================================================
        // Top Filter Tabs
        // =========================================================
        // When a tab filter is active, completely take over Load More and
        // page-number clicks so the legacy filter_pagination.js handler
        // cannot iterate and slideDown the hidden cards.
        document.addEventListener('click', function (evt) {
            let target = evt.target.closest('.pagination_load_more, [data-pagination]');
            if (!target) return;
            let area = target.closest('.ttbm_filter_area');
            if (!area) return;
            if (!area.querySelector('.filter_item.ttbm-tab-hidden')) return;

            evt.stopImmediatePropagation();
            evt.preventDefault();

            let $area = $(area);
            let matched = $area.find('.filter_item').not('.ttbm-tab-hidden, .search_of');
            let totalMatched = matched.length;
            let pp = parseInt($area.find('input[name="pagination_per_page"]').val(), 10);
            if (isNaN(pp) || pp < 1) pp = totalMatched;

            let page;
            if (target.classList.contains('pagination_load_more')) {
                page = parseInt(target.getAttribute('data-load-more'), 10) || 0;
                let hiddenInMatched = matched.filter(':hidden').length;
                page = hiddenInMatched > 0 ? page + 1 : 0;
                target.setAttribute('data-load-more', String(page));
            } else {
                page = parseInt(target.getAttribute('data-pagination'), 10) || 0;
                $area.find('[data-pagination]').removeClass('active_pagination');
                $(target).addClass('active_pagination');
            }

            let style = $area.find('input[name="pagination_style"]').val();
            let startIdx = (style === 'load_more') ? 0 : page * pp;
            let endIdx = (style === 'load_more') ? (page + 1) * pp : (page + 1) * pp;

            matched.each(function (idx) {
                if (idx >= startIdx && idx < endIdx) {
                    $(this).removeClass('dNone').show();
                } else {
                    $(this).hide();
                }
            });
            $area.find('.filter_item.ttbm-tab-hidden, .filter_item.search_of').hide();

            let visibleNow = matched.filter(':visible').length;
            $area.find('.qty_count').html(visibleNow);
            $area.find('.total_filter_qty').html(totalMatched);

            if (style === 'load_more') {
                if (matched.filter(':hidden').length === 0) {
                    $area.find('.pagination_load_more').attr('disabled', 'disabled');
                } else {
                    $area.find('.pagination_load_more').removeAttr('disabled');
                }
            }
        }, true);

        $(document).on('click', '.ttbm-tab-btn', function () {

            $(this).closest('.ttbm-filter-tabs').find('.ttbm-tab-btn').removeClass('ttbm-tab-active');
            $(this).addClass('ttbm-tab-active');

            let filter = $(this).data('filter-tab');

            let parent = $(this).closest('.ttbm_filter_area');
            if (!parent.length) parent = $(this).closest('.all_filter_item').parent();
            if (!parent.find('.filter_item').length) parent = $(document);

            let perPage = parseInt(parent.find('input[name="pagination_per_page"]').val(), 10);
            if (isNaN(perPage) || perPage < 1) perPage = parent.find('.filter_item').length;

            let now = new Date();
            now.setHours(0, 0, 0, 0);

            // Calendar week: Monday (start) to Sunday (end)
            let dayOfWeek = now.getDay(); // 0 = Sun, 1 = Mon, ... 6 = Sat
            let daysSinceMonday = (dayOfWeek + 6) % 7;
            let weekStart = new Date(now);
            weekStart.setDate(weekStart.getDate() - daysSinceMonday);
            let weekEnd = new Date(weekStart);
            weekEnd.setDate(weekEnd.getDate() + 6);

            // Step 1: classify every card — match vs. not match. data-upcoming is the
            // next departure; it is empty for a tour without one, which then only
            // shows under "All Tours" (data-date falls back to the publish date).
            parent.find('.filter_item').each(function () {

                let item = $(this);
                let itemDate = item.attr('data-upcoming');
                if (typeof itemDate === 'undefined') itemDate = item.attr('data-date');
                let matches = false;

                if (filter === 'all') {
                    matches = true;
                } else if (itemDate) {
                    let tourDate = new Date(itemDate + 'T00:00:00');
                    if (filter === 'week') {
                        matches = (tourDate >= weekStart && tourDate <= weekEnd);
                    } else if (filter === 'month') {
                        matches = (tourDate.getMonth() === now.getMonth() &&
                                   tourDate.getFullYear() === now.getFullYear());
                    } else if (filter === 'year') {
                        matches = (tourDate.getFullYear() === now.getFullYear());
                    }
                }

                item.toggleClass('ttbm-tab-hidden', !matches);
            });

            // Step 2: paginate within the matched set (first perPage visible, rest hidden).
            // Cards the left sidebar filters rejected (.search_of) stay out of it.
            let matched = parent.find('.filter_item').not('.ttbm-tab-hidden, .search_of');
            let totalMatched = matched.length;

            parent.find('.filter_item.ttbm-tab-hidden, .filter_item.search_of').hide();
            matched.each(function (idx) {
                let item = $(this);
                if (idx < perPage) {
                    item.removeClass('dNone').show();
                } else {
                    item.hide();
                }
            });

            // Step 3: reset & toggle Load More / pagination area
            let loadMoreBtn = parent.find('.pagination_load_more');
            loadMoreBtn.attr('data-load-more', '0').removeAttr('disabled');
            parent.find('[data-pagination]').removeClass('active_pagination');
            parent.find('[data-pagination="0"]').addClass('active_pagination');

            if (totalMatched <= perPage) {
                parent.find('.pagination_area').hide();
            } else {
                parent.find('.pagination_area').show();
            }

            // Step 4: update "Showing X of Y" + empty-state notice
            let visibleCount = Math.min(perPage, totalMatched);
            parent.find('.qty_count').html(visibleCount);
            parent.find('.total_filter_qty').html(totalMatched);

            if (totalMatched === 0) {
                parent.find('.search_result_empty').slideDown('fast');
                parent.find('.filter_short_result').slideUp('fast');
            } else {
                parent.find('.search_result_empty').slideUp('fast');
                parent.find('.filter_short_result').slideDown('fast');
            }
        });

        // Activity filter is handled in filter_pagination.js (.ttbm_item_filter_by_activity).
        // =========================================================
        // Mobile Left Filter Toggle
        // =========================================================
        function ttbmSetupMobileFilterToggle() {
            $('.ttbm_filter_area .leftSidebar').each(function () {
                let sidebar = $(this);
                let filterBody = sidebar.children('.ttbm_filter').first();
                let toggle = sidebar.find('.ttbm-mobile-filter-toggle').first();
                let showLabel = toggle.data('show-label') || ttbmT('show_filters', 'Show filters');

                if (filterBody.length < 1 || toggle.length < 1) {
                    return;
                }

                if (window.matchMedia('(max-width: 767px)').matches) {
                    if (!sidebar.hasClass('ttbm-mobile-filter-ready')) {
                        filterBody.hide();
                        toggle
                            .removeClass('is-open')
                            .attr('aria-expanded', 'false')
                            .find('.ttbm-mobile-filter-toggle-text')
                            .text(showLabel);
                        sidebar.addClass('ttbm-mobile-filter-ready');
                    }
                } else {
                    filterBody.show();
                    toggle
                        .removeClass('is-open')
                        .attr('aria-expanded', 'true')
                        .find('.ttbm-mobile-filter-toggle-text')
                        .text(showLabel);
                    sidebar.removeClass('ttbm-mobile-filter-ready');
                }
            });
        }

        ttbmSetupMobileFilterToggle();

        $(window).on('resize', function () {
            ttbmSetupMobileFilterToggle();
        });

        $(document).on('click', '.ttbm_filter_area .ttbm-mobile-filter-toggle', function () {
            if (!window.matchMedia('(max-width: 767px)').matches) {
                return;
            }

            let toggle = $(this);
            let sidebar = toggle.closest('.leftSidebar');
            let filterBody = sidebar.children('.ttbm_filter').first();
            let isOpen = toggle.hasClass('is-open');
            let showLabel = toggle.data('show-label') || ttbmT('show_filters', 'Show filters');
            let hideLabel = toggle.data('hide-label') || ttbmT('hide_filters', 'Hide filters');

            toggle
                .toggleClass('is-open', !isOpen)
                .attr('aria-expanded', !isOpen ? 'true' : 'false')
                .find('.ttbm-mobile-filter-toggle-text')
                .text(!isOpen ? hideLabel : showLabel);

            filterBody.stop(true, true).slideToggle(220);
        });

    });
}(jQuery));
