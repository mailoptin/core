import $ from 'jquery';
import mailoptin_globals from 'mailoptin_globals';

"use strict";

/**
 * Spin to win. RegisterScripts.php adds this file only to pages with a wheel campaign, after
 * mailoptin.js, which mixes these methods into its mailoptin_optin object (so `this` is that object).
 */
(window.mailoptin_features = window.mailoptin_features || []).push({
    name: 'wheel',
    methods: {
        /**
         * Spin to win: turn the wheel to the slice the site drew (never chosen here), then put the prize where
         * the form was. Text goes in with .text(), so nothing from the response is read as HTML.
         *
         * @param {object} container the campaign
         * @param {object} wheel the prize: slice, type, label, code, url, button, text, cart_token, emailed, already
         */
        wheel_result: function (container, wheel, email) {
            var self = this, $c = $(container), $dial = $c.find('.mo-wheel-dial').first(), $rotor = $dial.find('.mo-wheel-rotor');
            var $form = $c.find('.mo-wheel-form').first(), $result = $c.find('.mo-wheel-result').first();

            var show = function () {
                // The box is a live region that was always there, so its new text is read out; focus moves to it.
                $result.empty().append(self.wheel_result_html(wheel, $c)).addClass('mo-wheel-result-on');
                $form.hide();
                $result.trigger('focus');
                if (wheel.cart_token) self.wheel_apply(wheel.cart_token, $result, email);
            };

            if (wheel.already || wheel.slice === null || wheel.slice === undefined || !$rotor.length) return show();

            var n = parseInt($dial.data('slices'), 10) || 1, pointer = parseInt($dial.data('pointer'), 10) || 0, step = 360 / n;
            // Five full turns, then the slice's middle under the pointer, a little off-centre so it looks natural.
            var jitter = (Math.random() - 0.5) * step * 0.6;
            var target = 360 * 5 + pointer - wheel.slice * step + jitter;
            var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            var duration = reduced ? 400 : 4800;

            $c.find('.mo-optin-form-submit-button').prop('disabled', true);
            $rotor.css({transition: 'transform ' + duration + 'ms cubic-bezier(.12,.75,.15,1)', transform: 'rotate(' + target + 'deg)'});

            setTimeout(show, duration + 350);
        },

        wheel_result_html: function (wheel, $c) {
            var $box = $('<div class="mo-wheel-result-inner"></div>');
            var add = function (tag, cls, text) {
                if (!text) return null;
                return $('<' + tag + '>').addClass(cls).text(text).appendTo($box);
            };

            if (wheel.already) {
                add('div', 'mo-wheel-result-title', wheel.message);
                return $box;
            }

            if (wheel.type === 'none' || !wheel.type) {
                add('div', 'mo-wheel-result-title', wheel.title);
                add('p', '', wheel.text);
                return $box;
            }

            add('div', 'mo-wheel-eyebrow', wheel.win_label);
            add('div', 'mo-wheel-result-title', wheel.type === 'link' ? wheel.title : wheel.label);
            add('p', '', wheel.text);

            if (wheel.code) {
                var $prize = $('<div class="mo-wheel-prize"></div>').appendTo($box);
                $('<span class="mo-wheel-code"></span>').text(wheel.code).appendTo($prize);
                $('<button type="button" class="mo-wheel-copy"></button>').text(mailoptin_globals.wheel_copy || 'Copy')
                    .attr('data-code', wheel.code).attr('data-copied', mailoptin_globals.wheel_copied || 'Copied').appendTo($prize);
            }

            if (wheel.url && /^https?:\/\//i.test(wheel.url)) {
                $('<a class="mo-wheel-action" target="_blank" rel="noopener"></a>').attr('href', wheel.url).text(wheel.button || wheel.url).appendTo($box);
            }

            var lines = [];
            // A free product is put in the cart; a coupon is applied to it.
            if (wheel.cart_token) lines.push((wheel.type === 'product' ? mailoptin_globals.wheel_in_cart : mailoptin_globals.wheel_discount_in_cart) || '');
            var emailed = wheel.emailed ? (mailoptin_globals.wheel_emailed || '') : '';
            if (emailed) lines.push(emailed);
            lines = $.grep(lines, function (l) { return l !== ''; });
            // The cart line can change once the cart has answered (wheel_apply); the emailed line stays.
            if (lines.length) add('p', 'mo-wheel-check', lines.join(' ')).css('margin-top', '14px').attr('data-emailed', emailed);

            return $box;
        },

        /** Puts a won shop coupon (and a free product) in the cart, then refreshes the mini cart. */
        wheel_apply: function (token, $result, email) {
            $.post(mailoptin_globals.mailoptin_ajaxurl.toString().replace('%%endpoint%%', 'wheel_apply'), {token: token, email: email || ''}, function (res) {
                var $check = $result.find('.mo-wheel-check'), say = function (text) {
                    $check.text($.grep([text || '', $check.attr('data-emailed') || ''], function (l) { return l !== ''; }).join(' '));
                };
                if (res && res.success && res.data && res.data.applied) {
                    $(document.body).trigger('wc_fragment_refresh');
                    // A coupon on an empty cart has nothing to take money off yet.
                    if (res.data.empty) say(mailoptin_globals.wheel_cart_empty);
                } else {
                    // Not in the cart after all: say so, rather than claim it is.
                    say(mailoptin_globals.wheel_not_in_cart);
                }
            }, 'json').fail(function () {
                // Refused (an expired or used code, no cart) or no answer: it isn't in the cart.
                var $check = $result.find('.mo-wheel-check');
                $check.text($.grep([mailoptin_globals.wheel_not_in_cart || '', $check.attr('data-emailed') || ''], function (l) { return l !== ''; }).join(' '));
            });
        }
    }
});

// The Copy button next to a won discount code.
$(function () {
    // Namespaced, so this file running twice still copies once.
    $(document).off('click.mo-wheel-copy').on('click.mo-wheel-copy', '.mo-wheel-copy', function (e) {
        e.preventDefault();
        var button = $(this), code = String(button.attr('data-code') || ''), label = button.text();
        var done = function () {
            button.text(button.attr('data-copied') || label);
            setTimeout(function () { button.text(label); }, 2000);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(code).then(done, function () {});
        } else {
            var $t = $('<textarea readonly style="position:absolute;left:-9999px"></textarea>').val(code).appendTo('body');
            $t[0].select();
            try { document.execCommand('copy'); done(); } catch (err) {}
            $t.remove();
        }
    });
});
