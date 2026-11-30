/* ==========================================================================
   Meu Bolso — Lançamento de despesa por voz (Versão A: 100% navegador)
   Web Speech API (pt-BR, grátis) + parser de regras tolerante.
   Zero tokens, zero API externa. Usado por app/control/Financas/DespesaForm.php
   via onclick="MeuBolsoVoz.start(this)".
   ========================================================================== */
(function () {
    'use strict';

    // ---------- utilidades ----------
    function norm(s) {
        return (s || '').toLowerCase()
            .normalize('NFD').replace(/[̀-ͯ]/g, '') // tira acentos
            .replace(/\s+/g, ' ').trim();
    }
    function escapeRe(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
    function cap(w) { return w ? w.charAt(0).toUpperCase() + w.slice(1) : w; }

    function formatBRL(n) {
        var s = Number(n).toFixed(2);
        var p = s.split('.');
        p[0] = p[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        return p[0] + ',' + p[1];
    }

    // ---------- números por extenso (pt-BR), fallback quando não vêm dígitos ----------
    var NUM_WORDS = {
        'zero': 0, 'um': 1, 'uma': 1, 'dois': 2, 'duas': 2, 'tres': 3, 'quatro': 4,
        'cinco': 5, 'seis': 6, 'sete': 7, 'oito': 8, 'nove': 9, 'dez': 10, 'onze': 11,
        'doze': 12, 'treze': 13, 'quatorze': 14, 'catorze': 14, 'quinze': 15,
        'dezesseis': 16, 'dezessete': 17, 'dezesete': 17, 'dezoito': 18, 'dezenove': 19,
        'vinte': 20, 'trinta': 30, 'quarenta': 40, 'cinquenta': 50, 'sessenta': 60,
        'setenta': 70, 'oitenta': 80, 'noventa': 90, 'cem': 100, 'cento': 100,
        'duzentos': 200, 'trezentos': 300, 'quatrocentos': 400, 'quinhentos': 500,
        'seiscentos': 600, 'setecentos': 700, 'oitocentos': 800, 'novecentos': 900,
        'mil': 1000
    };
    function palavrasParaNumero(tokens) {
        var total = 0, atual = 0, found = false;
        tokens.forEach(function (t) {
            if (t === 'e') return;
            if (!NUM_WORDS.hasOwnProperty(t)) return;
            var v = NUM_WORDS[t];
            if (v === 1000) { atual = (atual === 0 ? 1 : atual); total += atual * 1000; atual = 0; }
            else { atual += v; }
            found = true;
        });
        return found ? (total + atual) : null;
    }
    function parseNum(raw) {
        raw = raw.replace(/\s/g, '');
        if (raw.indexOf(',') > -1) return parseFloat(raw.replace(/\./g, '').replace(',', '.'));
        var parts = raw.split('.');
        if (parts.length === 2 && parts[1].length <= 2) return parseFloat(raw);
        return parseFloat(raw.replace(/\./g, ''));
    }

    // ---------- acesso aos campos do form ----------
    // Escopo: a LISTA e o FORM coexistem no DOM e têm campos de mesmo nome
    // (ex.: filtro 'valor'/'descricao'). Por isso buscamos SEMPRE dentro do
    // <form> do lançamento, nunca no document inteiro.
    var ctxRoot = document;
    function campo(name) { return ctxRoot.querySelector('[name="' + name + '"]'); }

    function setField(name, value) {
        var el = campo(name);
        if (!el) return;
        el.value = value;
        ['input', 'keyup', 'change', 'blur'].forEach(function (ev) {
            el.dispatchEvent(new Event(ev, { bubbles: true }));
        });
        if (window.jQuery) { jQuery(el).trigger('change'); }
    }

    function setSelectByValue(name, value) {
        var el = campo(name);
        if (!el) return;
        el.value = value;
        el.dispatchEvent(new Event('change', { bubbles: true }));
        if (window.jQuery) { jQuery(el).trigger('change'); }
    }

    // opções vivas de um select (ignora a vazia), já normalizadas
    function opcoes(name) {
        var el = campo(name);
        if (!el) return [];
        return Array.prototype.slice.call(el.options)
            .filter(function (o) { return o.value !== '' && norm(o.text); })
            .map(function (o) { return { value: o.value, text: o.text, n: norm(o.text) }; });
    }

    // apelidos falados extras, derivados do nome real da opção (não hard-coded por id)
    function apelidos(nNome) {
        if (nNome === 'banco do brasil') return ['bb', 'brasil', 'banco brasil'];
        if (nNome === 'nubank') return ['nu', 'nu bank'];
        return [];
    }

    // acha uma sequência de tokens (frase) dentro dos tokens normalizados ainda livres
    function acharFrase(normTokens, consumed, phraseNorm) {
        var pt = phraseNorm.split(' ');
        for (var i = 0; i + pt.length <= normTokens.length; i++) {
            var ok = true;
            for (var k = 0; k < pt.length; k++) {
                if (consumed[i + k] || normTokens[i + k] !== pt[k]) { ok = false; break; }
            }
            if (ok) return { start: i, len: pt.length };
        }
        return null;
    }

    function casarSelect(name, normTokens, consumed) {
        var opts = opcoes(name).sort(function (a, b) {
            return b.n.split(' ').length - a.n.split(' ').length; // mais específico primeiro
        });
        for (var i = 0; i < opts.length; i++) {
            var padroes = [opts[i].n].concat(apelidos(opts[i].n));
            for (var j = 0; j < padroes.length; j++) {
                var hit = acharFrase(normTokens, consumed, padroes[j]);
                if (hit) {
                    for (var c = hit.start; c < hit.start + hit.len; c++) consumed[c] = true;
                    return { value: opts[i].value, text: opts[i].text };
                }
            }
        }
        return null;
    }

    function casarData(normTokens, consumed) {
        var mapa = { 'anteontem': 2, 'ontem': 1, 'hoje': 0 };
        for (var i = 0; i < normTokens.length; i++) {
            if (consumed[i]) continue;
            if (mapa.hasOwnProperty(normTokens[i])) {
                consumed[i] = true;
                return { offset: mapa[normTokens[i]], rotulo: cap(normTokens[i]) };
            }
        }
        return null;
    }

    function extrairValor(originalTokens, normTokens, consumed) {
        // 1) dígitos: 50 | 50,90 | 1.234,56
        for (var i = 0; i < normTokens.length; i++) {
            if (consumed[i]) continue;
            var tk = originalTokens[i].replace(/^r\$?/i, '').replace(/reais?$/i, '');
            if (/^\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?$/.test(tk) || /^\d+(?:[.,]\d{1,2})?$/.test(tk)) {
                consumed[i] = true;
                return parseNum(tk);
            }
        }
        // 2) por extenso
        var run = [], start = -1;
        for (var j = 0; j < normTokens.length; j++) {
            if (consumed[j]) { if (start >= 0) break; else continue; }
            var t = normTokens[j];
            if (NUM_WORDS.hasOwnProperty(t) || (t === 'e' && start >= 0)) {
                if (start < 0) start = j;
                run.push(j);
            } else if (start >= 0) { break; }
        }
        if (start >= 0) {
            var val = palavrasParaNumero(run.map(function (ix) { return normTokens[ix]; }));
            if (val != null && val > 0) { run.forEach(function (ix) { consumed[ix] = true; }); return val; }
        }
        return null;
    }

    var STOP = {
        'de': 1, 'do': 1, 'da': 1, 'dos': 1, 'das': 1, 'no': 1, 'na': 1, 'nos': 1, 'nas': 1,
        'em': 1, 'com': 1, 'e': 1, 'por': 1, 'pra': 1, 'para': 1, 'reais': 1, 'real': 1,
        'r': 1, 'rs': 1, 'centavos': 1, 'gastei': 1, 'paguei': 1, 'comprei': 1, 'valor': 1
    };

    function montarDescricao(originalTokens, normTokens, consumed) {
        var out = [];
        for (var i = 0; i < originalTokens.length; i++) {
            if (consumed[i]) continue;
            if (STOP[normTokens[i]]) continue;
            out.push(cap(originalTokens[i]));
        }
        return out.join(' ').trim();
    }

    // ---------- parsing principal ----------
    function processar(transcript) {
        var originalTokens = (transcript || '').trim().split(/\s+/).filter(Boolean);
        var normTokens = originalTokens.map(norm);
        var consumed = originalTokens.map(function () { return false; });

        var data = casarData(normTokens, consumed);
        var banco = casarSelect('banco_id', normTokens, consumed);
        var categoria = casarSelect('categoria_id', normTokens, consumed);
        var valor = extrairValor(originalTokens, normTokens, consumed);
        var descricao = montarDescricao(originalTokens, normTokens, consumed);

        return { transcript: transcript, data: data, banco: banco, categoria: categoria, valor: valor, descricao: descricao };
    }

    function setData(offset) {
        var d = new Date(); d.setDate(d.getDate() - offset);
        var p = function (n) { return ('0' + n).slice(-2); };
        setField('data_hora', p(d.getDate()) + '/' + p(d.getMonth() + 1) + '/' + d.getFullYear());
        var rotulo = { 0: 'hoje', 1: 'ontem', 2: 'anteontem' }[offset];
        ctxRoot.querySelectorAll('.desp-datebtn').forEach(function (b) {
            b.classList.toggle('active', norm(b.textContent) === rotulo);
        });
    }

    // ---------- aplica o resultado no form + feedback ----------
    function aplicar(resumo, btn) {
        var partes = [];
        if (resumo.descricao) { setField('descricao', resumo.descricao); partes.push(resumo.descricao); }
        if (resumo.valor != null) { setField('valor', formatBRL(resumo.valor)); partes.push('R$ ' + formatBRL(resumo.valor)); }
        if (resumo.banco) { setSelectByValue('banco_id', resumo.banco.value); partes.push(resumo.banco.text); }
        if (resumo.categoria) { setSelectByValue('categoria_id', resumo.categoria.value); partes.push(resumo.categoria.text); }
        if (resumo.data) { setData(resumo.data.offset); partes.push(resumo.data.rotulo); }
        else { setData(0); } // sem menção de data = hoje

        var box = feedbackBox(btn);
        if (box) {
            var faltando = [];
            if (resumo.valor == null) faltando.push('valor');
            if (!resumo.descricao) faltando.push('descrição');
            var html = '<div class="desp-voz-ouvi">&ldquo;' + escapeHtml(resumo.transcript) + '&rdquo;</div>'
                + '<div class="desp-voz-resumo">' + (partes.length ? escapeHtml(partes.join(' · ')) : 'nada reconhecido') + '</div>';
            if (faltando.length) html += '<div class="desp-voz-aviso">confira: ' + faltando.join(', ') + '</div>';
            box.innerHTML = html;
            box.style.display = 'block';
        }
    }
    function escapeHtml(s) {
        return (s || '').replace(/[&<>"]/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
        });
    }
    function feedbackBox(btn) {
        var wrap = btn && btn.closest ? btn.closest('.desp-voz') : null;
        return wrap ? wrap.querySelector('.desp-voz-feedback') : null;
    }

    // ---------- captura de voz ----------
    function suportado() {
        return !!(window.SpeechRecognition || window.webkitSpeechRecognition);
    }

    // fixa o escopo no form do botão e executa parse + preenchimento
    function run(texto, btn) {
        ctxRoot = (btn && btn.closest && btn.closest('form')) || document;
        var resumo = processar(texto);
        aplicar(resumo, btn);
        return resumo;
    }

    window.MeuBolsoVoz = {
        start: function (btn) {
            if (!suportado()) {
                var box = feedbackBox(btn);
                if (box) { box.style.display = 'block'; box.innerHTML = '<div class="desp-voz-aviso">Seu navegador não suporta reconhecimento de voz. Use o Chrome no Android.</div>'; }
                return;
            }
            var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
            var rec = new SR();
            rec.lang = 'pt-BR';
            rec.interimResults = false;
            rec.maxAlternatives = 1;
            rec.continuous = false;

            btn.classList.add('ouvindo');
            var textoOriginal = btn.getAttribute('data-label') || btn.textContent;
            btn.setAttribute('data-label', textoOriginal);

            rec.onresult = function (ev) {
                run(ev.results[0][0].transcript, btn);
            };
            rec.onerror = function (ev) {
                var box = feedbackBox(btn);
                if (box) {
                    box.style.display = 'block';
                    var msg = ev.error === 'not-allowed' ? 'Permissão do microfone negada.'
                        : ev.error === 'no-speech' ? 'Não ouvi nada. Tente de novo.'
                            : 'Erro no reconhecimento (' + ev.error + ').';
                    box.innerHTML = '<div class="desp-voz-aviso">' + msg + '</div>';
                }
            };
            rec.onend = function () { btn.classList.remove('ouvindo'); };

            try { rec.start(); } catch (e) { btn.classList.remove('ouvindo'); }
        },

        // usado em testes: aplica um texto como se tivesse sido falado
        aplicarTexto: function (texto, btn) {
            btn = btn || document.querySelector('.desp-voz-btn');
            return run(texto, btn);
        }
    };
})();
