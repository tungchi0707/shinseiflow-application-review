(function(){
                var tcarmFormFieldAiTranslate = window.tcarmFormFieldAiTranslate || {};
                var tcarmFormFieldAiI18n = tcarmFormFieldAiTranslate.i18n || window.tcarmAdminI18n || {};
                var tcarmFormFieldBaseLanguage = tcarmFormFieldAiTranslate.baseLanguage || 'en';
                var tcarmFormFieldTargetLanguages = Array.isArray(tcarmFormFieldAiTranslate.targetLanguages) ? tcarmFormFieldAiTranslate.targetLanguages : [];

                function t(key, fallback){
                    return typeof tcarmFormFieldAiI18n[key] === 'string' && tcarmFormFieldAiI18n[key] !== '' ? tcarmFormFieldAiI18n[key] : fallback;
                }

                function setTcarmFormFieldAiMessage(message, type){
                    var messageEl = document.getElementById('tcarm-form-field-ai-translate-message');
                    if (!messageEl) return;
                    messageEl.textContent = message || '';
                    messageEl.className = 'tcarm-ai-translate-message' + (type ? ' is-' + type : '');
                }

                function getTcarmActiveFormFieldLang(card){
                    var activeTab = card.querySelector('.tcarm-form-field-lang-tab.is-active');
                    return activeTab ? activeTab.getAttribute('data-tcarm-form-field-lang') : tcarmFormFieldBaseLanguage;
                }

                function updateTcarmFormFieldAiButton(card){
                    var action = document.getElementById('tcarm-form-field-ai-translate-action');
                    var button = document.getElementById('tcarm-form-field-ai-translate-button');
                    if (!action || !button) return;
                    var lang = getTcarmActiveFormFieldLang(card);
                    var show = tcarmFormFieldTargetLanguages.indexOf(lang) !== -1;
                    action.hidden = !show;
                    button.disabled = !show || card.getAttribute('data-tcarm-ai-translating') === '1';
                    if (!show) {
                        setTcarmFormFieldAiMessage('', '');
                    }
                }

                function choiceContext(card, input, targetLang){
                    var editor = card.querySelector('.tcarm-form-settings-editor-panel');
                    var panel = input.closest('[data-tcarm-form-field-panel]');
                    var field = input.closest('[data-tcarm-choice-field]');
                    var row = input.closest('.tcarm-choice-translation-row');
                    if (!editor || !editor.contains(input) || input.disabled || !panel || panel.getAttribute('data-tcarm-form-field-panel') !== targetLang || !field || !row) return null;
                    var fieldKey = field.getAttribute('data-tcarm-choice-field');
                    var rowId = row.getAttribute('data-tcarm-choice-id');
                    var cards = Array.from(editor.querySelectorAll('.tcarm-mini-field-card')).filter(function(item){ return item.getAttribute('data-field') === fieldKey; });
                    if (!rowId || cards.length !== 1) return null;
                    var fieldCard = cards[0];
                    var type = fieldCard.querySelector('select[name$="[type]"]');
                    if (!type || !/^(dropdown|radio|checkbox_group)$/.test(type.value)) return null;
                    var baseRows = Array.from(fieldCard.querySelectorAll('.tcarm-dropdown-choice-row')).filter(function(item){ return item.getAttribute('data-tcarm-choice-id') === rowId; });
                    if (baseRows.length !== 1) return null;
                    var baseRow = baseRows[0];
                    var baseLabel = baseRow.querySelector('input[name$="[label]"]');
                    var value = baseRow.querySelector('input[name$="[value]"]');
                    var sourceInput = baseLabel;
                    if (tcarmFormFieldBaseLanguage !== 'ja') {
                        var sources = Array.from(editor.querySelectorAll('.tcarm-choice-translation-input')).filter(function(item){
                            var sourcePanel = item.closest('[data-tcarm-form-field-panel]');
                            var sourceField = item.closest('[data-tcarm-choice-field]');
                            var sourceRow = item.closest('.tcarm-choice-translation-row');
                            return !item.disabled && sourcePanel && sourcePanel.getAttribute('data-tcarm-form-field-panel') === tcarmFormFieldBaseLanguage && sourceField && sourceField.getAttribute('data-tcarm-choice-field') === fieldKey && sourceRow && sourceRow.getAttribute('data-tcarm-choice-id') === rowId;
                        });
                        sourceInput = sources.length === 1 ? sources[0] : null;
                    }
                    if (!baseLabel || !value) return null;
                    return {input:input, source:sourceInput, field:fieldCard, row:baseRow, targetRow:row, fieldKey:fieldKey, rowId:rowId, type:type.value, value:value.value, baseLabel:baseLabel.value, sourceValue:sourceInput ? sourceInput.value : ''};
                }

                function choiceUnchanged(card, entry, targetLang){
                    if (!card.isConnected || !card.contains(entry.input) || !entry.source || !card.contains(entry.source) || (entry.input.value || '').trim() !== '') return false;
                    var current = choiceContext(card, entry.input, targetLang);
                    return current && current.field === entry.field && current.row === entry.row && current.targetRow === entry.targetRow && current.fieldKey === entry.fieldKey && current.rowId === entry.rowId && current.source === entry.source && current.type === entry.type && current.value === entry.value && current.baseLabel === entry.baseLabel && current.sourceValue === entry.sourceValue;
                }

                function sourceWithinLimits(source){
                    var keys = Object.keys(source), total = 0;
                    if (keys.length > 100) return false;
                    // UTF-8 byte counts also protect hosts where the PHP handler lacks mbstring.
                    var encoder = new TextEncoder();
                    return keys.every(function(key){
                        var length = encoder.encode(source[key]).length;
                        total += length;
                        return encoder.encode(key).length <= 120 && length <= 2000 && total <= 20000;
                    });
                }

                function initTcarmFormFieldAiTranslate(card){
                    var button = document.getElementById('tcarm-form-field-ai-translate-button');
                    var spinner = document.getElementById('tcarm-form-field-ai-translate-spinner');
                    if (!button) return;
                    updateTcarmFormFieldAiButton(card);
                    button.addEventListener('click', function(){
                        if (card.getAttribute('data-tcarm-ai-translating') === '1') return;
                        var targetLang = getTcarmActiveFormFieldLang(card);
                        if (!targetLang || tcarmFormFieldTargetLanguages.indexOf(targetLang) === -1) {
                            setTcarmFormFieldAiMessage(t('aiSelectTargetLanguage', 'Please select the target language.'), 'error');
                            return;
                        }

                        var source = Object.create(null);
                        var choiceTargets = Object.create(null);
                        var choiceSequence = 0;
                        var emptyTargetCount = 0;
                        card.querySelectorAll('[data-tcarm-field-language-input="1"][data-tcarm-field-language="' + targetLang + '"]').forEach(function(targetInput){
                            var key = targetInput.getAttribute('data-tcarm-field-translation-key');
                            if (!key || (targetInput.value || '').trim() !== '') {
                                return;
                            }
                            emptyTargetCount++;
                            var sourceInput = null;
                            card.querySelectorAll('[data-tcarm-field-language-input="1"][data-tcarm-field-language="' + tcarmFormFieldBaseLanguage + '"]').forEach(function(input){
                                if (!sourceInput && input.getAttribute('data-tcarm-field-translation-key') === key) {
                                    sourceInput = input;
                                }
                            });
                            var sourceValue = sourceInput ? (sourceInput.value || '').trim() : '';
                            if (sourceValue === '') {
                                return;
                            }
                            source[key] = sourceValue;
                        });
                        // Reuse the existing choice identity; request aliases are short and never persisted.
                        var editor = card.querySelector('.tcarm-form-settings-editor-panel');
                        if (editor) editor.querySelectorAll('.tcarm-choice-translation-input').forEach(function(input){
                            if ((input.value || '').trim() !== '') return;
                            var entry = choiceContext(card, input, targetLang);
                            if (!entry) return;
                            emptyTargetCount++;
                            if (!entry.source || entry.sourceValue.trim() === '') return;
                            var key;
                            do { key = 'choice:' + choiceSequence++; } while (Object.prototype.hasOwnProperty.call(source, key));
                            source[key] = entry.sourceValue.trim();
                            choiceTargets[key] = entry;
                        });

                        if (!emptyTargetCount) {
                            setTcarmFormFieldAiMessage(t('aiNoEmptyTargets', 'There are no empty fields to translate.'), 'error');
                            return;
                        }
                        if (Object.keys(source).length === 0) {
                            setTcarmFormFieldAiMessage(t('aiSourceEmpty', 'The source language fields are empty. Enter content in the base language before translating.'), 'error');
                            return;
                        }
                        if (!sourceWithinLimits(source)) {
                            setTcarmFormFieldAiMessage(t('aiFailed', 'AI translation failed.'), 'error');
                            return;
                        }

                        card.setAttribute('data-tcarm-ai-translating', '1');
                        button.disabled = true;
                        if (spinner) spinner.classList.add('is-active');
                        setTcarmFormFieldAiMessage(t('aiTranslating', 'Translating...'), 'loading');

                        var params = new URLSearchParams();
                        params.append('action', 'tcarm_ai_translate_strings');
                        params.append('nonce', tcarmFormFieldAiTranslate.nonce);
                        params.append('target_lang', targetLang);
                        Object.keys(source).forEach(function(key){
                            params.append('source[' + key + ']', source[key]);
                        });

                        fetch(tcarmFormFieldAiTranslate.ajaxUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                            body: params.toString()
                        }).then(function(response){
                            return response.json();
                        }).then(function(json){
                            if (!json || !json.success) {
                                throw new Error(json && json.data && json.data.message ? json.data.message : t('aiFailed', 'AI translation failed.'));
                            }
                            var translations = json.data && json.data.translations || {};
                            var result = translations[targetLang];
                            // Do not apply a silently truncated/partial API response.
                            if (getTcarmActiveFormFieldLang(card) !== targetLang || !result || Array.isArray(result) || Object.keys(source).some(function(key){
                                return !Object.prototype.hasOwnProperty.call(result, key) || typeof result[key] !== 'string' || result[key].trim() === '';
                            })) throw new Error(t('aiFailed', 'AI translation failed.'));
                            var filled = 0;
                            var skipped = false;
                            Object.keys(source).forEach(function(key){
                                if (Object.prototype.hasOwnProperty.call(choiceTargets, key)) {
                                    var entry = choiceTargets[key];
                                    if (!choiceUnchanged(card, entry, targetLang)) { skipped = true; return; }
                                    entry.input.value = result[key];
                                    entry.input.dispatchEvent(new Event('input', {bubbles:true}));
                                    entry.input.dispatchEvent(new Event('change', {bubbles:true}));
                                    filled++;
                                    return;
                                }
                                card.querySelectorAll('[data-tcarm-field-language-input="1"][data-tcarm-field-language="' + targetLang + '"]').forEach(function(input){
                                    if (input.getAttribute('data-tcarm-field-translation-key') === key && (input.value || '').trim() === '') {
                                        input.value = result[key];
                                        input.dispatchEvent(new Event('change', {bubbles:true}));
                                        filled++;
                                    }
                                });
                            });
                            if (skipped) {
                                setTcarmFormFieldAiMessage(t('aiFailed', 'AI translation failed.'), 'error');
                            } else if (filled > 0) {
                                setTcarmFormFieldAiMessage(t('aiFilledCurrentLanguage', 'Translations were inserted into empty fields in the current language tab. Please review before saving.'), 'success');
                            } else {
                                setTcarmFormFieldAiMessage(t('aiNoFillableTargets', 'There were no empty fields available for translation.'), 'error');
                            }
                        }).catch(function(error){
                            setTcarmFormFieldAiMessage(error.message || t('aiFailed', 'AI translation failed.'), 'error');
                        }).finally(function(){
                            card.removeAttribute('data-tcarm-ai-translating');
                            updateTcarmFormFieldAiButton(card);
                            if (spinner) spinner.classList.remove('is-active');
                        });
                    });
                }

                var cards = document.querySelectorAll('.tcarm-form-settings-form');
                cards.forEach(function(card){
                    initTcarmFormFieldAiTranslate(card);
                    card.addEventListener('click', function(event){
                        var tab = event.target.closest('.tcarm-form-field-lang-tab');
                        if (!tab) { return; }
                        event.preventDefault();
                        var lang = tab.getAttribute('data-tcarm-form-field-lang');
                        card.querySelectorAll('.tcarm-form-field-lang-tab').forEach(function(item){
                            var active = item === tab;
                            item.classList.toggle('is-active', active);
                            item.setAttribute('aria-selected', active ? 'true' : 'false');
                        });
                        card.querySelectorAll('.tcarm-form-field-lang-panel').forEach(function(panel){
                            panel.classList.toggle('is-active', panel.getAttribute('data-tcarm-form-field-panel') === lang);
                        });
                        updateTcarmFormFieldAiButton(card);
                    });
                });

                function updateTcarmConsentRequiredState(group){
                    var showCheckbox = group.querySelector('.tcarm-consent-show-checkbox-input');
                    var required = group.querySelector('.tcarm-consent-required-input');
                    if (!showCheckbox || !required) return;
                    if (!showCheckbox.checked) {
                        required.checked = false;
                        required.disabled = true;
                    } else {
                        required.disabled = false;
                    }
                    var requiredLabel = required.closest('.tcarm-consent-required');
                    if (requiredLabel) {
                        requiredLabel.classList.toggle('is-disabled', required.disabled);
                    }
                }

                document.querySelectorAll('.tcarm-consent-group').forEach(function(group){
                    updateTcarmConsentRequiredState(group);
                    var showCheckbox = group.querySelector('.tcarm-consent-show-checkbox-input');
                    if (showCheckbox) {
                        showCheckbox.addEventListener('change', function(){
                            updateTcarmConsentRequiredState(group);
                        });
                    }
                });
            })();
