/* ==========================================================================
   SmartAssist Frontend Interactions (Vanilla JavaScript)
   Progressive enhancement: every form and link also works server-side in PHP.
   ========================================================================== */
(function () {
    'use strict';

    const root = document.documentElement;
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const CSRF_TOKEN = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';

    // ----------------------------------------------------------------------
    // Toast Notification Helper
    // ----------------------------------------------------------------------
    function showToast(message, type) {
        const region = document.getElementById('sa-toast-region');
        if (!region || !message) return;

        const toast = document.createElement('div');
        toast.className = 'sa-toast sa-toast--' + (type === 'error' ? 'error' : 'success');
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        toast.textContent = message;
        region.appendChild(toast);

        window.setTimeout(function () {
            toast.remove();
        }, 3600);
    }

    function updateBasketBadges(itemCount) {
        const count = Number(itemCount) || 0;
        const label = count === 1 ? '1 item in basket' : count + ' items in basket';
        document.querySelectorAll('[data-basket-count-label]').forEach(function (el) {
            el.textContent = label;
        });
    }

    // ----------------------------------------------------------------------
    // Accessibility Toggles (Persisted in PHP session + localStorage)
    // ----------------------------------------------------------------------
    function persistPreference(setting, value) {
        const body = new URLSearchParams();
        body.append('csrf_token', CSRF_TOKEN);
        body.append('setting', setting);
        body.append('value', value);

        return fetch('api/preferences.php', {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
            },
            body: body.toString()
        }).catch(function () {
            // Session persistence fallback handled by localStorage
        });
    }

    document.querySelectorAll('[data-toggle-text-size]').forEach(function (btn) {
        btn.addEventListener('click', function (ev) {
            ev.preventDefault();
            const current = root.getAttribute('data-text-size') === 'large' ? 'large' : 'normal';
            const next = current === 'large' ? 'normal' : 'large';
            root.setAttribute('data-text-size', next);
            try { localStorage.setItem('sa_text_size', next); } catch (e) {}

            document.querySelectorAll('[data-toggle-text-size]').forEach(function (b) {
                b.textContent = 'Text: ' + (next === 'large' ? 'Large' : 'Normal');
                b.classList.toggle('is-active', next === 'large');
                b.setAttribute('aria-pressed', next === 'large' ? 'true' : 'false');
            });

            persistPreference('text_size', next);
        });
    });

    document.querySelectorAll('[data-toggle-contrast]').forEach(function (btn) {
        btn.addEventListener('click', function (ev) {
            ev.preventDefault();
            const current = root.getAttribute('data-contrast') === 'high';
            const next = !current;
            root.setAttribute('data-contrast', next ? 'high' : 'normal');
            try { localStorage.setItem('sa_contrast', next ? 'high' : 'normal'); } catch (e) {}

            document.querySelectorAll('[data-toggle-contrast]').forEach(function (b) {
                b.textContent = 'Higher contrast: ' + (next ? 'On' : 'Off');
                b.classList.toggle('is-active', next);
                b.setAttribute('aria-pressed', next ? 'true' : 'false');
            });

            persistPreference('high_contrast', next ? '1' : '0');
        });
    });

    document.querySelectorAll('[data-toggle-colorblind]').forEach(function (btn) {
        btn.addEventListener('click', function (ev) {
            ev.preventDefault();
            const current = root.getAttribute('data-colorblind') === 'on';
            const next = !current;
            root.setAttribute('data-colorblind', next ? 'on' : 'off');
            try { localStorage.setItem('sa_colorblind', next ? 'on' : 'off'); } catch (e) {}

            document.querySelectorAll('[data-toggle-colorblind]').forEach(function (b) {
                b.textContent = 'Colorblind: ' + (next ? 'On' : 'Off');
                b.classList.toggle('is-active', next);
                b.setAttribute('aria-pressed', next ? 'true' : 'false');
            });

            persistPreference('colorblind', next ? '1' : '0');
        });
    });

    // ----------------------------------------------------------------------
    // Text-to-Speech (Web Speech API) — TalkBack-style Tap-to-Speak + Double-Tap to Activate
    // ----------------------------------------------------------------------
    var armedTtsEl = null;

    function clearArmedTts() {
        if (armedTtsEl) {
            armedTtsEl.removeAttribute('data-tts-armed');
            armedTtsEl = null;
        }
    }

    function normalizeSpeechText(text) {
        return String(text)
            .replace(/₱\s*([\d,]+)\.00\b/g, '$1 pesos')
            .replace(/₱\s*([\d,]+)\.(\d{2})\b/g, '$1 pesos and $2 centavos')
            .replace(/₱/g, ' pesos ')
            .replace(/[·•|]/g, ', ')
            .replace(/→/g, ' to ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    function speakText(text, onEnd) {
        if (!('speechSynthesis' in window) || !text) {
            return;
        }
        var cleanText = normalizeSpeechText(text);
        if (!cleanText) {
            return;
        }
        window.speechSynthesis.cancel();
        var utter = new SpeechSynthesisUtterance(cleanText);
        utter.lang = 'en-US';
        utter.rate = 0.96;
        if (typeof onEnd === 'function') {
            utter.onend = onEnd;
            utter.onerror = onEnd;
        }
        window.speechSynthesis.speak(utter);
    }

    function describeElementForTts(el) {
        var card = el.closest('.sa-product-card');
        if (card) {
            var titleEl = card.querySelector('.sa-product-card__title');
            var badgeEl = card.querySelector('.sa-status-badge');
            var priceEl = card.querySelector('.sa-product-card__price');
            var pName = titleEl ? titleEl.innerText.replace(/\s+/g, ' ').trim() : '';
            var pStatus = badgeEl ? badgeEl.innerText.replace(/\s+/g, ' ').trim() : '';
            var pPrice = priceEl ? priceEl.innerText.replace(/\s+/g, ' ').trim() : '';
            var btnText = (el.innerText || el.getAttribute('aria-label') || '').replace(/\s+/g, ' ').trim();

            var parts = [];
            if (pName) parts.push(pName);
            if (pStatus) parts.push(pStatus);
            if (pPrice) parts.push(pPrice);
            if (btnText && btnText.toLowerCase().indexOf(pName.toLowerCase()) === -1 && btnText.toLowerCase() !== pStatus.toLowerCase()) {
                parts.push(btnText);
            }
            if (!el.disabled) {
                parts.push('Tap again to select.');
            }
            return parts.join(', ');
        }

        var label = el.getAttribute('aria-label')
            || (el.innerText || '').replace(/\s+/g, ' ').trim()
            || el.getAttribute('placeholder')
            || el.value
            || '';
        var tag = el.tagName.toLowerCase();
        var roleHint = tag === 'a' ? 'link' : (tag === 'button' ? 'button' : '');
        return (label ? label + '. ' : '') + (roleHint ? roleHint + '. ' : '') + (el.disabled ? 'Disabled.' : 'Tap again to select.');
    }

    function updateTtsModeButtons(isOn) {
        document.querySelectorAll('[data-toggle-tts]').forEach(function (b) {
            b.innerHTML = '&#128266; TTS: ' + (isOn ? 'On' : 'Off');
            b.classList.toggle('is-active', isOn);
            b.setAttribute('aria-pressed', isOn ? 'true' : 'false');
        });
    }

    document.querySelectorAll('[data-toggle-tts]').forEach(function (btn) {
        btn.addEventListener('click', function (ev) {
            ev.preventDefault();
            var next = root.getAttribute('data-tts') !== 'on';
            root.setAttribute('data-tts', next ? 'on' : 'off');
            try { localStorage.setItem('sa_tts', next ? 'on' : 'off'); } catch (e) {}
            clearArmedTts();
            updateTtsModeButtons(next);
            persistPreference('tts', next ? '1' : '0');

            if (next) {
                speakText('Text to speech enabled. Tap once to hear an item, tap twice to open or select.');
            } else {
                speakText('Text to speech disabled.');
            }
        });
    });

    // Global capture listener: when TTS mode is ON, 1st tap speaks & arms, 2nd tap activates
    document.addEventListener('click', function (ev) {
        if (root.getAttribute('data-tts') !== 'on') {
            return;
        }
        var target = ev.target;
        if (!target || typeof target.closest !== 'function') {
            return;
        }
        if (target.closest('[data-toggle-tts]') || target.closest('[data-tts-toggle]')) {
            return;
        }

        // Form inputs/selects: focus immediately, read label once without "Tap again" spam
        var formField = target.closest('input, select, textarea, label');
        if (formField) {
            clearArmedTts();
            var fieldLabel = '';
            if (formField.tagName.toLowerCase() === 'label') {
                fieldLabel = (formField.innerText || '').replace(/\s+/g, ' ').trim();
            } else {
                var id = formField.getAttribute('id');
                var lbl = id ? document.querySelector('label[for="' + id + '"]') : null;
                fieldLabel = (lbl ? lbl.innerText : '') || formField.getAttribute('aria-label') || formField.getAttribute('placeholder') || '';
                fieldLabel = fieldLabel.replace(/\s+/g, ' ').trim();
            }
            if (fieldLabel) {
                speakText(fieldLabel);
            }
            return;
        }

        var interactive = target.closest('a, button, [role="button"]');
        if (interactive) {
            if (interactive.disabled) {
                ev.preventDefault();
                clearArmedTts();
                speakText(describeElementForTts(interactive));
                return;
            }
            if (armedTtsEl !== interactive) {
                ev.preventDefault();
                ev.stopPropagation();
                ev.stopImmediatePropagation();
                clearArmedTts();
                armedTtsEl = interactive;
                interactive.setAttribute('data-tts-armed', 'true');
                speakText(describeElementForTts(interactive));
                return;
            }
            // Second tap on the already-armed element -> allow normal action
            clearArmedTts();
            return;
        }

        // Non-interactive text click -> read clicked block aloud
        clearArmedTts();
        var textBlock = target.closest('h1, h2, h3, p, li, .sa-alert, .sa-product-card, .sa-card');
        if (textBlock) {
            var txt = (textBlock.innerText || '').replace(/\s+/g, ' ').trim();
            if (txt) {
                speakText(txt);
            }
        }
    }, true);

    // Per-button Listen controls (e.g. Staff Dashboard)
    function setTtsButtonsState(speaking) {
        document.querySelectorAll('[data-tts-toggle]').forEach(function (b) {
            b.classList.toggle('is-active', speaking);
            b.setAttribute('aria-pressed', speaking ? 'true' : 'false');
            b.innerHTML = speaking ? '&#9724; Stop Audio' : '&#128266; Listen';
        });
    }

    document.querySelectorAll('[data-tts-toggle]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!('speechSynthesis' in window)) {
                alert('Text-to-Speech is not supported in this browser.');
                return;
            }
            if (window.speechSynthesis.speaking) {
                window.speechSynthesis.cancel();
                setTtsButtonsState(false);
                return;
            }
            var txt = btn.getAttribute('data-tts-text') || '';
            if (txt) {
                setTtsButtonsState(true);
                speakText(txt, function () { setTtsButtonsState(false); });
            }
        });
    });

    // ----------------------------------------------------------------------
    // AJAX Add to Basket on Product Cards (keeps scroll position & feedback)
    // ----------------------------------------------------------------------
    function bindAddToBasketForms(scope) {
        (scope || document).querySelectorAll('form[data-ajax-add-basket]').forEach(function (form) {
            if (form.dataset.bound === '1') return;
            form.dataset.bound = '1';

            form.addEventListener('submit', function (ev) {
                ev.preventDefault();
                const submitBtn = form.querySelector('button[type="submit"]');
                if (!submitBtn || submitBtn.disabled) return;

                const originalText = submitBtn.textContent;
                submitBtn.disabled = true;
                submitBtn.textContent = 'Adding...';

                const formData = new FormData(form);
                const endpoint = form.getAttribute('action') || 'api/basket.php';
                fetch(endpoint, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: formData
                })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (data && data.ok) {
                            if (data.summary) {
                                updateBasketBadges(data.summary.item_count);
                            }
                            showToast(data.message || 'Added to basket.', 'success');
                            if (root.getAttribute('data-tts') === 'on') {
                                speakText(data.message || 'Added to basket.');
                            }
                            submitBtn.textContent = 'Added!';
                            window.setTimeout(function () {
                                submitBtn.textContent = originalText;
                                submitBtn.disabled = false;
                            }, 900);
                        } else {
                            var errMsg = (data && data.message) || 'Could not add product.';
                            showToast(errMsg, 'error');
                            if (root.getAttribute('data-tts') === 'on') {
                                speakText(errMsg);
                            }
                            submitBtn.textContent = originalText;
                            submitBtn.disabled = false;
                        }
                    })
                    .catch(function () {
                        // Graceful fallback to standard form submit
                        form.submit();
                    });
            });
        });
    }
    bindAddToBasketForms(document);

    // ----------------------------------------------------------------------
    // Browse Page: Auto-submit Filter Dropdowns + "Show more products"
    // ----------------------------------------------------------------------
    document.querySelectorAll('[data-auto-submit-filter]').forEach(function (selectEl) {
        selectEl.addEventListener('change', function () {
            if (selectEl.form) {
                selectEl.form.submit();
            }
        });
    });

    const showMoreBtn = document.getElementById('sa-show-more-btn');
    const productGrid = document.getElementById('sa-product-grid');
    if (showMoreBtn && productGrid) {
        showMoreBtn.addEventListener('click', function (ev) {
            ev.preventDefault();
            if (showMoreBtn.disabled) return;

            const offset = parseInt(showMoreBtn.dataset.offset || '0', 10);
            const limit = parseInt(showMoreBtn.dataset.limit || '12', 10);
            const params = new URLSearchParams({
                q: showMoreBtn.dataset.q || '',
                category: showMoreBtn.dataset.category || 'all',
                floor: showMoreBtn.dataset.floor || 'all',
                availability: showMoreBtn.dataset.availability || 'all',
                sort: showMoreBtn.dataset.sort || 'name_asc',
                limit: String(limit),
                offset: String(offset)
            });

            const originalLabel = showMoreBtn.textContent;
            showMoreBtn.disabled = true;
            showMoreBtn.textContent = 'Loading more...';

            fetch('api/products.php?' + params.toString(), {
                headers: { 'Accept': 'application/json' }
            })
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (!data || !data.ok) {
                        showToast((data && data.message) || 'Could not load more products.', 'error');
                        showMoreBtn.disabled = false;
                        showMoreBtn.textContent = originalLabel;
                        return;
                    }

                    const existingIds = new Set();
                    productGrid.querySelectorAll('[data-product-id]').forEach(function (card) {
                        existingIds.add(String(card.getAttribute('data-product-id')));
                    });

                    let appended = 0;
                    const temp = document.createElement('div');
                    (data.items || []).forEach(function (item) {
                        const pid = String(item.id);
                        if (existingIds.has(pid)) return;
                        existingIds.add(pid);

                        temp.innerHTML = item.html;
                        const node = temp.firstElementChild;
                        if (node) {
                            productGrid.appendChild(node);
                            bindAddToBasketForms(node);
                            appended++;
                        }
                    });

                    const shownCountEl = document.getElementById('sa-shown-count');
                    if (shownCountEl) {
                        shownCountEl.textContent = String(productGrid.querySelectorAll('[data-product-id]').length);
                    }

                    showMoreBtn.dataset.offset = String(data.next_offset || (offset + appended));

                    if (!data.has_more || appended === 0) {
                        showMoreBtn.style.display = 'none';
                    } else {
                        showMoreBtn.disabled = false;
                        showMoreBtn.textContent = originalLabel;
                    }
                })
                .catch(function () {
                    showToast('Network error loading more products.', 'error');
                    showMoreBtn.disabled = false;
                    showMoreBtn.textContent = originalLabel;
                });
        });
    }

    // ----------------------------------------------------------------------
    // Product Details Quantity Stepper
    // ----------------------------------------------------------------------
    document.querySelectorAll('[data-qty-stepper]').forEach(function (stepper) {
        const input = stepper.querySelector('input[type="number"]');
        const decBtn = stepper.querySelector('[data-qty-dec]');
        const incBtn = stepper.querySelector('[data-qty-inc]');
        if (!input || !decBtn || !incBtn) return;

        const min = parseInt(input.min || '1', 10);
        const max = parseInt(input.max || '99', 10);

        function sync() {
            let val = parseInt(input.value || String(min), 10);
            if (isNaN(val) || val < min) val = min;
            if (val > max) val = max;
            input.value = String(val);
            decBtn.disabled = val <= min;
            incBtn.disabled = val >= max;
        }

        decBtn.addEventListener('click', function () {
            input.value = String(parseInt(input.value || '1', 10) - 1);
            sync();
        });
        incBtn.addEventListener('click', function () {
            input.value = String(parseInt(input.value || '1', 10) + 1);
            sync();
        });
        input.addEventListener('change', sync);
        sync();
    });

    // ----------------------------------------------------------------------
    // Prevent Accidental Double-Click Submissions on Standard Forms
    // ----------------------------------------------------------------------
    document.querySelectorAll('form[data-prevent-double-submit]').forEach(function (form) {
        form.addEventListener('submit', function (ev) {
            if (form.dataset.submitting === '1') {
                ev.preventDefault();
                return;
            }
            form.dataset.submitting = '1';
            const btn = form.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
                if (btn.dataset.loadingText) {
                    btn.textContent = btn.dataset.loadingText;
                }
            }
        });
    });

    // ----------------------------------------------------------------------
    // Accessible Confirmation Dialog (e.g. Clear Basket)
    // ----------------------------------------------------------------------
    const modalBackdrop = document.getElementById('sa-confirm-modal');
    const modalTitle = document.getElementById('sa-confirm-modal-title');
    const modalDesc = document.getElementById('sa-confirm-modal-desc');
    const modalCancel = document.getElementById('sa-confirm-modal-cancel');
    const modalProceed = document.getElementById('sa-confirm-modal-proceed');
    let pendingForm = null;

    if (modalBackdrop && modalCancel && modalProceed) {
        document.querySelectorAll('form[data-confirm-message]').forEach(function (form) {
            form.addEventListener('submit', function (ev) {
                if (form.dataset.confirmed === '1') return;
                ev.preventDefault();
                pendingForm = form;
                if (modalTitle) modalTitle.textContent = form.dataset.confirmTitle || 'Please confirm';
                if (modalDesc) modalDesc.textContent = form.dataset.confirmMessage || 'Are you sure you want to continue?';
                modalBackdrop.classList.add('is-open');
                modalProceed.focus();
            });
        });

        function closeModal() {
            modalBackdrop.classList.remove('is-open');
            pendingForm = null;
        }

        modalCancel.addEventListener('click', closeModal);
        modalBackdrop.addEventListener('click', function (ev) {
            if (ev.target === modalBackdrop) closeModal();
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && modalBackdrop.classList.contains('is-open')) {
                closeModal();
            }
        });
        modalProceed.addEventListener('click', function () {
            if (pendingForm) {
                pendingForm.dataset.confirmed = '1';
                pendingForm.submit();
            }
            closeModal();
        });
    }

    // ----------------------------------------------------------------------
    // Copy Request Code Button on Confirmation / Track Screen
    // ----------------------------------------------------------------------
    document.querySelectorAll('[data-copy-code]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const code = btn.getAttribute('data-copy-code') || '';
            if (!code) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code).then(function () {
                    showToast('Copied request code ' + code + '.', 'success');
                }).catch(function () {
                    showToast('Request code: ' + code, 'success');
                });
            } else {
                showToast('Request code: ' + code, 'success');
            }
        });
    });

    // ----------------------------------------------------------------------
    // Debouncing & Throttling Utilities — O(1) timer/timestamp overhead
    // ----------------------------------------------------------------------
    function debounce(fn, delayMs) {
        var timer = null;
        return function () {
            var ctx = this;
            var args = arguments;
            if (timer) window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                fn.apply(ctx, args);
            }, delayMs);
        };
    }

    function throttle(fn, limitMs) {
        var lastRun = 0;
        return function () {
            var now = Date.now();
            if (now - lastRun >= limitMs) {
                lastRun = now;
                return fn.apply(this, arguments);
            }
        };
    }

    // Debounce live search filter inputs (350ms) on browse/staff/admin
    document.querySelectorAll('form[method="get"] input[name="q"], form[method="get"] input[name="pq"]').forEach(function (inp) {
        var form = inp.closest('form');
        if (!form) return;
        inp.addEventListener('input', debounce(function () {
            if (inp.value.trim().length >= 2 || inp.value.trim().length === 0) {
                form.submit();
            }
        }, 450));
    });

    // Throttle rapid double-clicks on standalone action buttons
    document.querySelectorAll('form[data-prevent-double-submit]').forEach(function (form) {
        var submitting = false;
        form.addEventListener('submit', throttle(function (ev) {
            if (submitting) {
                ev.preventDefault();
                return;
            }
            submitting = true;
        }, 1000));
    });
})();
