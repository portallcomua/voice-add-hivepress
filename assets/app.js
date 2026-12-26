/* Voice ADD — диктовка з маяками, фото, фон, CSV, друк інструкцій */
(function () {
	'use strict';
	var C = window.VA_CFG;
	if (!C) { return; }
	var S = C.S;

	function $(id) { return document.getElementById(id); }
	function norm(s) { return String(s).toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim(); }

	var ta = $('va_ta'), box = $('va_target'), msg = $('va_msg');
	var photos = [], listening = false, rec = null;
	var activeLine = -1, activeDef = null, fresh = false;

	/* ---------- Маяки ---------- */
	var defs = C.fields.slice();
	var aliasList = [], keyMap = {}, defByKey = {};
	defs.forEach(function (d) {
		defByKey[d.key] = d;
		d.aliases.forEach(function (a) {
			aliasList.push({ tokens: a.split(' '), def: d });
			if (!keyMap[a]) { keyMap[a] = d.key; }
		});
	});
	aliasList.sort(function (a, b) { return b.tokens.length - a.tokens.length || b.tokens.join('').length - a.tokens.join('').length; });
	var attrDef = null;
	defs.forEach(function (d) { if (d.kind === 'attr') { attrDef = d; } });
	// Атрибути магазину / HivePress також розпізнаються за назвою («Колір червоний»)
	var attrNameList = (C.attrNames || []).map(function (n) { return { name: n, tokens: norm(n).split(' ') }; })
		.filter(function (a) { return a.tokens[0]; })
		.sort(function (a, b) { return b.tokens.length - a.tokens.length; });
	var VALUE_WORDS = ['значення', 'значение', 'value', 'values'];
	var collecting = false, pendingName = [];

	function lineHead(line) { var p = line.indexOf(':'); return p < 0 ? null : norm(line.slice(0, p)); }
	function lineKey(line) { var h = lineHead(line); return h === null ? null : (keyMap[h] || null); }

	function matchBeacon(N, i) {
		for (var a = 0; a < aliasList.length; a++) {
			var t = aliasList[a].tokens, ok = true;
			if (i + t.length > N.length) { continue; }
			for (var k = 0; k < t.length; k++) {
				if (N[i + k] !== t[k]) { ok = false; break; }
			}
			if (ok) { return { def: aliasList[a].def, len: t.length }; }
		}
		for (var n = 0; n < attrNameList.length; n++) {
			var tk = attrNameList[n].tokens, ok2 = i + tk.length <= N.length;
			for (var j = 0; ok2 && j < tk.length; j++) {
				if (N[i + j] !== tk[j]) { ok2 = false; }
			}
			if (ok2) { return { attrName: attrNameList[n].name, len: tk.length }; }
		}
		return null;
	}

	/** Усередині рядка «Варіація» слова ціна/кількість/артикул — це текст варіації, а не маяки. */
	function inVariation() { return !!(activeDef && activeDef.key === 'variation'); }
	function filterMatch(m) {
		if (m && m.def && inVariation() && ['price', 'stock', 'sku'].indexOf(m.def.key) > -1) { return null; }
		return m;
	}

	/* ---------- Робота з рядками textarea ---------- */
	function setCaretEnd(idx) {
		var lines = ta.value.split('\n'), off = 0;
		for (var i = 0; i < idx && i < lines.length; i++) { off += lines[i].length + 1; }
		off += (lines[idx] || '').length;
		try {
			ta.focus({ preventScroll: true });
			ta.setSelectionRange(off, off);
		} catch (e) { /* ok */ }
		var lh = parseFloat(window.getComputedStyle(ta).lineHeight) || 20;
		ta.scrollTop = Math.max(0, idx * lh - ta.clientHeight / 2);
	}

	function showTarget(label) {
		box.hidden = false;
		box.textContent = '🎯 ' + S.target + ': ' + label;
	}

	/** Курсор одразу стає після «Маяк: » у відповідному рядку. */
	function activate(def) {
		var lines = ta.value.split('\n'), idx = -1;
		if (def.kind !== 'repeat') {
			for (var i = 0; i < lines.length; i++) {
				if (lineKey(lines[i]) === def.key) { idx = i; break; }
			}
		}
		if (idx < 0) {
			while (lines.length && lines[lines.length - 1].trim() === '') { lines.pop(); }
			lines.push(def.label + ': ');
			idx = lines.length - 1;
			fresh = false;
		} else {
			fresh = lines[idx].slice(lines[idx].indexOf(':') + 1).trim() !== '';
		}
		ta.value = lines.join('\n');
		activeLine = idx;
		activeDef = def;
		setCaretEnd(idx);
		showTarget(def.label);
	}

	/* Атрибути: «Атрибут колір значення червоний значення жовтий» */
	function insertAttrLine(label) {
		var lines = ta.value.split('\n'), key = norm(label), ap = norm(attrDef.label), last = -1, i, h;
		for (i = 0; i < lines.length; i++) {
			h = lineHead(lines[i]);
			if (h === key) { return i; }
			if (h !== null && (h === ap || h.indexOf(ap + ' ') === 0)) { last = i; }
		}
		var at = last >= 0 ? last + 1 : lines.length;
		lines.splice(at, 0, label + ': ');
		ta.value = lines.join('\n');
		return at;
	}

	function finishName() {
		var raw = pendingName.join(' ').replace(/[:,.]+$/, '').trim();
		pendingName = []; collecting = false;
		if (!raw) { return false; }
		var label = attrDef.label + ' ' + raw.charAt(0).toUpperCase() + raw.slice(1);
		var idx = insertAttrLine(label);
		activeLine = idx;
		activeDef = { kind: 'list', label: label, key: 'attr-line' };
		fresh = false;
		setCaretEnd(idx);
		showTarget(label);
		return true;
	}

	function enterMatch(m) {
		if (m.attrName) {
			pendingName = [m.attrName]; collecting = true;
			finishName();
		} else {
			enterBeacon(m.def);
		}
	}

	function enterBeacon(def) {
		collecting = false; pendingName = [];
		activate(def);
		if (def.kind === 'attr') {
			collecting = true;
			box.textContent = '🎯 ' + def.label + ' → … (' + (C.lang.indexOf('en') === 0 ? 'name, then “value”' : 'назва, потім «значення»') + ')';
		}
	}

	function writeToActive(words) {
		if (!words.length) { return; }
		if (activeLine < 0 || !activeDef) { activate(defs[0]); }
		var lines = ta.value.split('\n');
		if (activeLine >= lines.length) { activeLine = lines.length - 1; }
		var line = lines[activeLine], p = line.indexOf(':');
		if (p < 0) { return; }
		var head = line.slice(0, p + 1), val = line.slice(p + 1).trim();
		if (fresh) { val = ''; fresh = false; }
		var text;
		if (activeDef.kind === 'list') {
			var items = [], cur = [];
			words.forEach(function (w) {
				if (w === ',') { if (cur.length) { items.push(cur.join(' ')); cur = []; } }
				else { cur.push(w); }
			});
			if (cur.length) { items.push(cur.join(' ')); }
			text = items.join(', ');
			val = val ? val.replace(/[,\s]+$/, '') + ', ' + text : text;
		} else {
			text = words.join(' ').replace(/\s+,/g, ',');
			val = val ? val + ' ' + text : text;
		}
		lines[activeLine] = head + ' ' + val;
		ta.value = lines.join('\n');
		setCaretEnd(activeLine);
	}

	/* Android Chrome у режимі continuous повторює фінальні результати («2», «2 кг», «2 кг»).
	   Відкидаємо вже оброблений початок фрази. */
	var lastFinal = { tokens: [], t: 0 };
	function dedupe(text) {
		var toks = text.split(/\s+/).filter(Boolean), nt = toks.map(norm), prev = lastFinal.tokens, now = Date.now();
		var out = toks;
		if (prev.length && now - lastFinal.t < 6000 && nt.length >= prev.length) {
			var same = true;
			for (var k = 0; k < prev.length; k++) { if (nt[k] !== prev[k]) { same = false; break; } }
			if (same) { out = toks.slice(prev.length); }
		}
		lastFinal = { tokens: nt, t: now };
		return out.join(' ');
	}

	/** skipKey — маяк, який уже активовано за проміжним результатом (щоб не робити двічі). */
	function handleFinal(text, skipKey) {
		var W = text.split(/\s+/).filter(Boolean);
		var N = W.map(function (w) { return norm(w); });
		var buf = [], i = 0;
		function flush() { if (buf.length) { writeToActive(buf); buf = []; } }
		while (i < W.length) {
			var m = filterMatch(matchBeacon(N, i));
			if (m) {
				flush();
				var skip = i === 0 && skipKey && ((m.def && m.def.key === skipKey) || (m.attrName && skipKey === 'attr:' + m.attrName));
				if (!skip) { enterMatch(m); }
				i += m.len;
				continue;
			}
			if (VALUE_WORDS.indexOf(N[i]) > -1 && (collecting || (activeDef && activeDef.key === 'attr-line'))) {
				flush();
				if (collecting) { finishName(); }
				i++;
				continue;
			}
			if (collecting) { pendingName.push(W[i].replace(/[:,]+$/, '')); i++; continue; }
			buf.push(N[i] === 'кома' || N[i] === 'comma' ? ',' : W[i]);
			i++;
		}
		flush();
	}

	/* ---------- Мікрофон ---------- */
	var mic = $('va_mic');
	var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
	var pre = { idx: -1, key: null };

	function micUI(on) {
		mic.textContent = on ? S.micStop : S.mic;
		mic.classList.toggle('is-on', on);
		if (on) { ta.setAttribute('inputmode', 'none'); } else { ta.removeAttribute('inputmode'); }
	}

	/** Маяк на початку фрази активується ще до завершення розпізнавання — курсор з'являється миттєво. */
	function preDetect(i, t) {
		if (pre.idx === i) { return; }
		var N = t.split(/\s+/).filter(Boolean).map(function (w) { return norm(w); });
		var m = filterMatch(matchBeacon(N, 0));
		if (m) { pre.idx = i; pre.key = m.def ? m.def.key : 'attr:' + m.attrName; enterMatch(m); }
	}

	if (!SR) {
		mic.addEventListener('click', function () { say(msg, '⚠️ ' + esc(S.noSpeech), 'is-err'); });
	} else {
		rec = new SR();
		rec.lang = C.lang;
		rec.continuous = true;
		rec.interimResults = true;
		rec.onresult = function (e) {
			var interim = '';
			for (var i = e.resultIndex; i < e.results.length; i++) {
				var r = e.results[i], t = r[0].transcript.trim();
				if (r.isFinal) {
					var clean = dedupe(t);
					if (clean) { handleFinal(clean, pre.idx === i && clean === t ? pre.key : null); }
					if (pre.idx === i) { pre.idx = -1; pre.key = null; }
				} else {
					preDetect(i, t);
					interim += ' ' + t;
				}
			}
			interim = interim.trim();
			if (interim && activeDef) { box.textContent = '🎯 ' + S.target + ': ' + activeDef.label + ' — ' + interim; }
			else if (activeDef && !collecting) { showTarget(activeDef.label); }
		};
		rec.onend = function () {
			pre.idx = -1; pre.key = null; lastFinal = { tokens: [], t: 0 };
			if (listening) { setTimeout(function () { try { rec.start(); } catch (x) { /* вже запущено */ } }, 150); }
		};
		rec.onerror = function (e) {
			if (e.error === 'not-allowed' || e.error === 'service-not-allowed' || e.error === 'audio-capture') {
				listening = false; micUI(false); say(msg, '⚠️ ' + esc(S.noSpeech), 'is-err');
			}
		};
		mic.addEventListener('click', function () {
			if (!listening) {
				listening = true; micUI(true);
				box.hidden = false; box.textContent = '🎙️ ' + S.listening;
				try { rec.start(); } catch (x) { /* ok */ }
			} else {
				listening = false; micUI(false);
				try { rec.stop(); } catch (x2) { /* ok */ }
			}
		});
	}
	// Ручний клік у рядок = нова ціль диктовки
	ta.addEventListener('click', syncFromCaret);
	ta.addEventListener('keyup', function (e) { if (e.key && e.key.indexOf('Arrow') === 0) { syncFromCaret(); } });
	function syncFromCaret() {
		var idx = ta.value.slice(0, ta.selectionStart).split('\n').length - 1;
		var line = ta.value.split('\n')[idx] || '';
		var k = lineKey(line), h = lineHead(line);
		collecting = false; pendingName = [];
		if (k && defByKey[k] && defByKey[k].kind !== 'attr') {
			activeLine = idx; activeDef = defByKey[k]; fresh = false; showTarget(activeDef.label);
		} else if (attrDef && h && h.indexOf(norm(attrDef.label) + ' ') === 0) {
			activeLine = idx; activeDef = { kind: 'list', label: line.slice(0, line.indexOf(':')), key: 'attr-line' }; fresh = false; showTarget(activeDef.label);
		}
	}

	/* ---------- Фото, живий вибір і превʼю фону ---------- */
	var cam = $('va_cam'), gal = $('va_gal'), bgWrap = $('va_bg_wrap'), bgNote = $('va_bg_note');
	var previewWrap = $('va_preview_wrap'), previewStage = $('va_preview_stage');
	var previewImg = $('va_preview_img'), previewStatus = $('va_preview_status');
	var bgRadios = document.querySelectorAll('input[name="va_bg"]');
	var camStream = null, camStarting = false, selectedPhoto = null, bgQueueRun = 0;
	cam.style.display = 'none';

	function stopCamera() {
		if (camStream) {
			camStream.getTracks().forEach(function (t) { try { t.stop(); } catch (e) {} });
			camStream = null;
		}
		cam.srcObject = null;
		cam.style.display = 'none';
	}
	window.addEventListener('beforeunload', stopCamera);
	document.addEventListener('visibilitychange', function () {
		if (document.hidden && camStream) { stopCamera(); }
	});

	function getBg() {
		for (var i = 0; i < bgRadios.length; i++) { if (bgRadios[i].checked) { return bgRadios[i].value; } }
		return 'original';
	}
	function bgLabel(mode) {
		if (mode === 'transparent') { return S.bgTrans || 'Прозорий'; }
		if (mode === 'ffffff') { return S.bgWhite || 'Білий'; }
		return S.bgOrig || 'Оригінал';
	}
	function syncBgUI() {
		var active = getBg();
		for (var i = 0; i < bgRadios.length; i++) {
			var opt = bgRadios[i].closest ? bgRadios[i].closest('.va-bg-opt') : bgRadios[i].parentNode;
			if (opt && opt.classList) { opt.classList.toggle('is-active', bgRadios[i].value === active); }
		}
	}
	function setBgNote(text, cls) {
		if (!bgNote) { return; }
		bgNote.className = 'va-bg-note' + (cls ? ' ' + cls : '');
		bgNote.textContent = text || '';
	}
	function updatePhotoChrome(p) {
		if (!p || !p.el) { return; }
		var bg = p.processed || 'original';
		p.imgEl.src = p.data;
		p.el.classList.toggle('is-selected', p === selectedPhoto);
		p.el.classList.toggle('is-transparent', bg === 'transparent');
		p.el.classList.toggle('is-white', bg === 'ffffff');
		p.el.classList.toggle('is-loading', !!p.pendingBg);
		if (p.badgeEl) {
			if (p.pendingBg) {
				p.badgeEl.style.display = 'block';
				p.badgeEl.className = 'va-thumb-badge';
				p.badgeEl.textContent = '…';
			} else if (p.error) {
				p.badgeEl.style.display = 'block';
				p.badgeEl.className = 'va-thumb-badge is-err';
				p.badgeEl.textContent = '!';
			} else {
				p.badgeEl.style.display = 'none';
			}
		}
	}
	function renderPreview() {
		if (!previewWrap || !previewStage || !previewImg || !previewStatus) { return; }
		if (!photos.length) {
			selectedPhoto = null;
			previewWrap.style.display = 'none';
			previewImg.removeAttribute('src');
			if (bgWrap) { bgWrap.style.display = 'none'; }
			setBgNote('', '');
			return;
		}
		if (!selectedPhoto || photos.indexOf(selectedPhoto) === -1) {
			selectedPhoto = photos[photos.length - 1];
		}
		if (bgWrap) { bgWrap.style.display = ''; }
		previewWrap.style.display = 'block';
		previewImg.src = selectedPhoto.data;
		previewImg.alt = S.previewAlt || 'Превʼю фото';
		var shownMode = selectedPhoto.processed || 'original';
		var wantMode = getBg();
		previewStage.classList.toggle('is-transparent', shownMode === 'transparent');
		previewStage.classList.toggle('is-white', shownMode === 'ffffff');
		previewStage.classList.toggle('is-loading', !!selectedPhoto.pendingBg);
		var idx = photos.indexOf(selectedPhoto) + 1;
		if (selectedPhoto.pendingBg) {
			previewStatus.className = 'va-preview-status';
			previewStatus.textContent = '⏳ ' + S.bgWork + ' (' + idx + '/' + photos.length + ')…';
		} else if (selectedPhoto.error && wantMode !== 'original') {
			previewStatus.className = 'va-preview-status is-err';
			previewStatus.textContent = '⚠️ ' + (S.bgErrShort || S.bgFail) + ': ' + selectedPhoto.error;
		} else {
			previewStatus.className = 'va-preview-status' + (shownMode !== 'original' ? ' is-ok' : '');
			previewStatus.textContent = (shownMode !== 'original' ? '✅ ' : '🖼️ ') + (S.bgReady || 'Превʼю') + ': ' + bgLabel(shownMode) + (photos.length > 1 ? ' · ' + idx + '/' + photos.length : '');
		}
		photos.forEach(updatePhotoChrome);
	}

	function shrink(source, w, h, cb) {
		var max = 1600, k = Math.min(1, max / Math.max(w, h));
		var c = document.createElement('canvas');
		c.width = Math.round(w * k); c.height = Math.round(h * k);
		c.getContext('2d').drawImage(source, 0, 0, c.width, c.height);
		cb(c.toDataURL('image/jpeg', 0.85));
	}

	/* Накладення білого фону локально на готовий прозорий PNG — миттєво і без зайвого виклику API */
	function compositeWhite(transparentDataUrl) {
		return new Promise(function (resolve, reject) {
			var im = new Image();
			im.onload = function () {
				var c = document.createElement('canvas');
				c.width = im.naturalWidth || im.width;
				c.height = im.naturalHeight || im.height;
				var ctx = c.getContext('2d');
				ctx.fillStyle = '#ffffff';
				ctx.fillRect(0, 0, c.width, c.height);
				ctx.drawImage(im, 0, 0);
				resolve(c.toDataURL('image/png'));
			};
			im.onerror = function () { reject(new Error('Canvas composite failed')); };
			im.src = transparentDataUrl;
		});
	}

	function post(fd) {
		return fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) {
			return r.text().then(function (txt) {
				var json = null;
				try { json = txt ? JSON.parse(txt) : null; } catch (e) { json = null; }
				if (!r.ok) {
					var msgErr = (json && json.data) ? String(json.data) : ('HTTP ' + r.status);
					return { success: false, data: msgErr };
				}
				if (!json) { return { success: false, data: S.netErr }; }
				return json;
			});
		});
	}
	function say(el, html, cls) { el.className = 'va-msg ' + (cls || ''); el.innerHTML = html; }
	function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }

	async function ensurePhotoBg(p, targetMode) {
		if (!p) { return false; }
		if (targetMode === 'original' || !C.hasRbg) {
			p.data = p.original;
			p.processed = 'original';
			p.error = '';
			updatePhotoChrome(p);
			return true;
		}
		if (targetMode === 'transparent' && p.transparent) {
			p.data = p.transparent;
			p.processed = 'transparent';
			p.error = '';
			updatePhotoChrome(p);
			return true;
		}
		if (targetMode === 'ffffff' && p.white) {
			p.data = p.white;
			p.processed = 'ffffff';
			p.error = '';
			updatePhotoChrome(p);
			return true;
		}
		if (p.pendingBg) {
			await p.pendingBg;
			if (p.transparent) {
				return ensurePhotoBg(p, getBg());
			}
			return false;
		}
		var fd0 = new FormData();
		fd0.append('action', C.actions.bg);
		fd0.append('nonce', C.nonce);
		fd0.append('image', p.original);
		fd0.append('bg', 'transparent');
		p.error = '';
		p.pendingBg = (async function () {
			try {
				var r0 = await post(fd0);
				if (r0 && r0.success && r0.data && r0.data.image) {
					p.transparent = r0.data.image;
					try {
						p.white = await compositeWhite(p.transparent);
					} catch (cwErr) {
						p.white = null;
					}
					p.error = '';
				} else {
					p.error = (r0 && r0.data) ? String(r0.data) : 'API error';
				}
			} catch (e0) {
				p.error = S.netErr;
			} finally {
				p.pendingBg = null;
			}
		})();
		renderPreview();
		await p.pendingBg;

		var curMode = getBg();
		if (curMode === 'original') {
			p.data = p.original;
			p.processed = 'original';
			renderPreview();
			return true;
		}
		if (p.transparent) {
			if (curMode === 'ffffff') {
				if (!p.white) {
					try { p.white = await compositeWhite(p.transparent); } catch (e1) { p.white = null; }
				}
				if (p.white) {
					p.data = p.white;
					p.processed = 'ffffff';
					renderPreview();
					return true;
				}
			}
			p.data = p.transparent;
			p.processed = 'transparent';
			renderPreview();
			return curMode === 'transparent';
		}
		p.data = p.original;
		p.processed = 'original';
		renderPreview();
		return false;
	}

	async function applyBgToAll(targetMode) {
		syncBgUI();
		if (!photos.length) {
			setBgNote('', '');
			return true;
		}
		var runId = ++bgQueueRun;
		if (targetMode === 'original' || !C.hasRbg) {
			photos.forEach(function (p) {
				p.data = p.original;
				p.processed = 'original';
				p.error = '';
			});
			renderPreview();
			setBgNote('', '');
			return true;
		}
		var failed = 0;
		for (var i = 0; i < photos.length; i++) {
			if (runId !== bgQueueRun) { return false; }
			var p = photos[i];
			var cached = (targetMode === 'transparent' && p.transparent) || (targetMode === 'ffffff' && p.white);
			if (!cached) {
				setBgNote('⏳ ' + S.bgWork + ' ' + (i + 1) + '/' + photos.length + '…', '');
			}
			var ok = await ensurePhotoBg(p, targetMode);
			if (!ok) { failed++; }
		}
		if (runId !== bgQueueRun) { return false; }
		if (failed > 0) {
			setBgNote('⚠️ ' + (S.bgErrShort || S.bgFail), 'is-err');
		} else {
			setBgNote('✅ ' + (S.bgDone || 'Фон оброблено') + ': ' + bgLabel(targetMode), 'is-ok');
		}
		renderPreview();
		return failed === 0;
	}

	function clearAllPhotos() {
		bgQueueRun++;
		photos = [];
		selectedPhoto = null;
		gal.innerHTML = '';
		renderPreview();
	}

	function addPhoto(data) {
		var p = { original: data, transparent: null, white: null, data: data, processed: 'original', pendingBg: null, error: '' };
		var wrap = document.createElement('div');
		wrap.className = 'va-thumb-item';
		var img = document.createElement('img');
		img.src = data;
		img.alt = S.previewAlt || 'Превʼю фото';
		img.className = 'va-thumb';
		img.addEventListener('click', function () {
			selectedPhoto = p;
			renderPreview();
		});
		var del = document.createElement('button');
		del.type = 'button';
		del.className = 'va-thumb-del';
		del.textContent = '×';
		del.title = S.removeBtn || S.remove;
		del.setAttribute('aria-label', S.removeBtn || S.remove);
		del.addEventListener('click', function (ev) {
			ev.stopPropagation();
			var idx = photos.indexOf(p);
			if (idx !== -1) { photos.splice(idx, 1); }
			wrap.remove();
			if (selectedPhoto === p) { selectedPhoto = photos.length ? photos[photos.length - 1] : null; }
			renderPreview();
		});
		var badge = document.createElement('span');
		badge.className = 'va-thumb-badge';
		badge.style.display = 'none';
		wrap.appendChild(img);
		wrap.appendChild(del);
		wrap.appendChild(badge);
		p.el = wrap;
		p.imgEl = img;
		p.badgeEl = badge;
		photos.push(p);
		selectedPhoto = p;
		gal.appendChild(wrap);
		renderPreview();
		var mode = getBg();
		if (C.hasRbg && mode !== 'original') {
			setBgNote('⏳ ' + S.bgWork + '…', '');
			ensurePhotoBg(p, mode).then(function (ok) {
				if (photos.indexOf(p) === -1) { return; }
				if (ok) {
					setBgNote('✅ ' + (S.bgDone || 'Фон оброблено') + ': ' + bgLabel(getBg()), 'is-ok');
				} else {
					setBgNote('⚠️ ' + (S.bgErrShort || S.bgFail), 'is-err');
				}
			});
		}
	}

	for (var br = 0; br < bgRadios.length; br++) {
		bgRadios[br].addEventListener('change', function () {
			applyBgToAll(getBg());
		});
	}
	syncBgUI();

	$('va_photo').addEventListener('click', function () {
		if (cam.videoWidth && camStream) {
			shrink(cam, cam.videoWidth, cam.videoHeight, addPhoto);
			return;
		}
		if (camStarting) { return; }
		if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
			camStarting = true;
			navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })
				.then(function (s) {
					camStarting = false;
					camStream = s;
					cam.srcObject = s;
					cam.style.display = 'block';
				})
				.catch(function () {
					camStarting = false;
					cam.style.display = 'none';
					$('va_files').click();
				});
		} else {
			$('va_files').click();
		}
	});
	$('va_file').addEventListener('click', function () { $('va_files').click(); });
	$('va_files').addEventListener('change', function () {
		Array.prototype.forEach.call(this.files, function (f) {
			var url = URL.createObjectURL(f), im = new Image();
			im.onload = function () { shrink(im, im.naturalWidth, im.naturalHeight, addPhoto); URL.revokeObjectURL(url); };
			im.onerror = function () {
				URL.revokeObjectURL(url);
				say(msg, '⚠️ ' + esc(S.imgLoadErr || 'Could not load image'), 'is-err');
			};
			im.src = url;
		});
		this.value = '';
	});
	$('va_clr').addEventListener('click', function () {
		clearAllPhotos();
	});

	/* ---------- Збереження ---------- */
	var btnSave = $('va_save');
	var saveLabel = btnSave.textContent;

	btnSave.addEventListener('click', async function () {
		btnSave.disabled = true; btnSave.textContent = S.saving;
		var warnBg = false;
		try {
			var bg = getBg();
			if (C.hasRbg && bg !== 'original') {
				for (var i = 0; i < photos.length; i++) {
					if (photos[i].pendingBg) {
						say(msg, '⏳ ' + S.bgWork + ' ' + (i + 1) + '/' + photos.length + '…');
						await photos[i].pendingBg;
					}
					if (photos[i].processed !== bg) {
						say(msg, '⏳ ' + S.bgWork + ' ' + (i + 1) + '/' + photos.length + '…');
						var okBg = await ensurePhotoBg(photos[i], bg);
						if (!okBg) { warnBg = true; }
					}
				}
			}
			var fd = new FormData();
			fd.append('action', C.actions.save); fd.append('nonce', C.nonce);
			fd.append('text', ta.value);
			fd.append('images', JSON.stringify(photos.map(function (p) { return p.data; })));
			var res = await post(fd);
			if (res.success) {
				var d = res.data, html = '✅ ' + S.created + ' <a href="' + esc(d.edit || '#') + '" target="_blank" rel="noopener">' + esc(d.title || '') + ' (ID ' + d.id + ')</a>';
				if (d.variations) { html += ' · ' + d.variations + ' var.'; }
				if (warnBg) { html += '<br>⚠️ ' + S.bgFail; }
				(d.warnings || []).forEach(function (w) { html += '<br>⚠️ ' + esc(w); });
				say(msg, html, 'is-ok');
				clearAllPhotos();
				ta.value = C.tpl; activeLine = -1; activeDef = null; box.hidden = true;
				if (typeof d.left === 'number' && d.left >= 0) {
					if ($('va_left')) { $('va_left').textContent = d.left; }
					var createdCounter = $('va_created');
					if (createdCounter) {
						var totalLimit = parseInt(createdCounter.getAttribute('data-limit') || '25', 10);
						createdCounter.textContent = Math.max(0, totalLimit - d.left);
					}
				}
			} else {
				say(msg, '❌ ' + esc(String(res.data || 'Error')), 'is-err');
			}
		} catch (e) {
			say(msg, '❌ ' + S.netErr, 'is-err');
		}
		btnSave.disabled = false; btnSave.textContent = saveLabel;
	});

	/* ---------- CSV: аналіз полів, співставлення, прогрес-бар імпорту та експорту ---------- */
	var modeRadios = document.querySelectorAll('input[name="va_csv_mode"]');
	var missingWrap = $('va_csv_missing_wrap');
	function getCsvMode() {
		var checked = document.querySelector('input[name="va_csv_mode"]:checked');
		return checked ? checked.value : 'create';
	}
	function syncCsvOpts() {
		if (missingWrap) {
			missingWrap.style.display = getCsvMode() === 'create' ? 'none' : 'block';
		}
	}
	Array.prototype.forEach.call(modeRadios, function (el) {
		el.addEventListener('change', syncCsvOpts);
	});
	syncCsvOpts();

	var CSV_STORAGE_KEY = 'vahp_csv_colmap_v1';
	function loadSavedColMap() {
		try {
			var raw = localStorage.getItem(CSV_STORAGE_KEY);
			return raw ? JSON.parse(raw) : {};
		} catch (e) { return {}; }
	}
	function saveColMapEntry(normHeader, targetKey) {
		try {
			var m = loadSavedColMap();
			if (targetKey) { m[normHeader] = targetKey; }
			else { delete m[normHeader]; }
			localStorage.setItem(CSV_STORAGE_KEY, JSON.stringify(m));
		} catch (e) {}
	}

	function normHeader(s) {
		return String(s == null ? '' : s)
			.replace(/^\uFEFF/, '')
			.toLowerCase()
			.replace(/[_\-.]+/g, ' ')
			.replace(/[^\p{L}\p{N}\s]/gu, ' ')
			.replace(/\s+/g, ' ')
			.trim();
	}
	function stripAttrPrefix(n) {
		return n.replace(/^(атрибут|attribute|attr|поле|field)\s+/i, '').trim();
	}

	function autoMatchHeader(headerText) {
		var targets = C.csvTargets || [];
		var rawMeta = String(headerText || '').replace(/^\uFEFF/, '').trim().match(/^meta:([A-Za-z0-9_-]+)$/i);
		if (rawMeta) { return 'meta:' + rawMeta[1].toLowerCase(); }
		var n = normHeader(headerText);
		if (!n) { return ''; }
		var nStripped = stripAttrPrefix(n);
		var saved = loadSavedColMap();
		if (saved[n] && targets.some(function (t) { return t.key === saved[n]; })) {
			return saved[n];
		}
		var i, j, t, al;
		// 1. Точний збіг із target.key / target.label / target.aliases
		for (i = 0; i < targets.length; i++) {
			t = targets[i];
			if (normHeader(t.key) === n || normHeader(t.label) === n) { return t.key; }
			al = t.aliases || [];
			for (j = 0; j < al.length; j++) {
				if (normHeader(al[j]) === n) { return t.key; }
			}
		}
		// 2. Збіг після зняття префіксу «Атрибут » / «Attribute » (наприклад, файл: «Ціна» → плагін: «Атрибут Ціна»)
		if (nStripped) {
			for (i = 0; i < targets.length; i++) {
				t = targets[i];
				if (stripAttrPrefix(normHeader(t.label)) === nStripped) { return t.key; }
				al = t.aliases || [];
				for (j = 0; j < al.length; j++) {
					if (stripAttrPrefix(normHeader(al[j])) === nStripped) { return t.key; }
				}
			}
		}
		return '';
	}

	function decodeCsvBytes(buf) {
		try {
			return new TextDecoder('utf-8', { fatal: true }).decode(buf);
		} catch (e) {
			try { return new TextDecoder('windows-1251').decode(buf); }
			catch (e2) { return new TextDecoder('utf-8').decode(buf); }
		}
	}

	function detectDelimiter(text) {
		var inQ = false, semi = 0, comma = 0;
		for (var i = 0; i < text.length; i++) {
			var ch = text[i];
			if (ch === '"') { inQ = !inQ; }
			else if (!inQ && (ch === '\n' || ch === '\r')) { break; }
			else if (!inQ) {
				if (ch === ';') { semi++; }
				else if (ch === ',') { comma++; }
			}
		}
		return semi >= comma ? ';' : ',';
	}

	function parseCsvMatrix(text, delim) {
		var s = String(text || '').replace(/^\uFEFF/, '');
		var rows = [], row = [], field = '', inQ = false;
		for (var i = 0; i < s.length; i++) {
			var ch = s[i];
			if (inQ) {
				if (ch === '"') {
					if (s[i + 1] === '"') { field += '"'; i++; }
					else { inQ = false; }
				} else {
					field += ch;
				}
			} else {
				if (ch === '"') {
					inQ = true;
				} else if (ch === delim) {
					row.push(field);
					field = '';
				} else if (ch === '\r') {
					if (s[i + 1] === '\n') { i++; }
					row.push(field);
					rows.push(row);
					row = [];
					field = '';
				} else if (ch === '\n') {
					row.push(field);
					rows.push(row);
					row = [];
					field = '';
				} else {
					field += ch;
				}
			}
		}
		if (field.length > 0 || row.length > 0) {
			row.push(field);
			rows.push(row);
		}
		return rows.filter(function (r) {
			return r.length > 1 || (r.length === 1 && String(r[0]).trim() !== '');
		});
	}

	var csvState = {
		fileName: '',
		delim: ';',
		headers: [],
		dataRows: [],
		mapping: []
	};
	var importAbort = false;
	var exportAbort = false;

	var csvFileEl = $('va_csv_file');
	var analyzeBtn = $('va_analyze');
	var mapWrap = $('va_csv_map_wrap');
	var mapBody = $('va_csv_map_body');
	var mapSummary = $('va_csv_summary');
	var progWrap = $('va_csv_prog_wrap');
	var progBar = $('va_csv_prog_bar');
	var progText = $('va_csv_prog_text');
	var viewImpBtn = $('va_csv_view_imported');
	var imp = $('va_import');
	var impStop = $('va_import_stop');

	function updateMapSummary() {
		if (!mapSummary) { return; }
		var mapped = csvState.mapping.filter(function (k) { return !!k; }).length;
		mapSummary.textContent =
			'📄 ' + csvState.fileName +
			' · ' + csvState.dataRows.length.toLocaleString() + ' ' + S.rowsCount +
			' · ' + csvState.headers.length + ' ' + S.colsCount +
			' · ' + mapped + ' ' + S.mappedCount +
			' (' + S.delimLabel + ' «' + csvState.delim + '»)';
	}

	function renderMappingTable() {
		if (!mapBody || !mapWrap) { return; }
		mapBody.innerHTML = '';
		var targets = C.csvTargets || [];
		var firstRow = csvState.dataRows[0] || [];

		csvState.headers.forEach(function (h, idx) {
			var tr = document.createElement('tr');
			var sample = '';
			for (var r = 0; r < Math.min(5, csvState.dataRows.length); r++) {
				var cand = String((csvState.dataRows[r] && csvState.dataRows[r][idx]) || '').trim();
				if (cand) { sample = cand; break; }
			}
			var tdCol = document.createElement('td');
			tdCol.innerHTML = '<strong>' + esc(h || ('#' + (idx + 1))) + '</strong>';

			var tdSample = document.createElement('td');
			tdSample.className = 'va-muted';
			tdSample.textContent = sample ? (sample.length > 60 ? sample.slice(0, 57) + '…' : sample) : '— (' + S.sampleEmpty + ')';

			var tdSel = document.createElement('td');
			var sel = document.createElement('select');
			sel.className = 'va-csv-select';
			var optSkip = document.createElement('option');
			optSkip.value = '';
			optSkip.textContent = S.skipCol;
			sel.appendChild(optSkip);

			targets.forEach(function (t) {
				var opt = document.createElement('option');
				opt.value = t.key;
				opt.textContent = t.label;
				sel.appendChild(opt);
			});
			var selectedKey = csvState.mapping[idx] || '';
			if ( /^meta:[A-Za-z0-9_-]+$/i.test( selectedKey ) && !targets.some( function ( t ) { return t.key === selectedKey; } ) ) {
				var customMetaOpt = document.createElement( 'option' );
				customMetaOpt.value = selectedKey;
				customMetaOpt.textContent = 'Custom meta → ' + selectedKey.slice( 5 );
				sel.appendChild( customMetaOpt );
			}
			sel.value = selectedKey;

			var tdStatus = document.createElement('td');
			function paintStatus() {
				var ok = !!csvState.mapping[idx];
				tdStatus.innerHTML = ok
					? '<span class="va-map-badge is-ok">✓ ' + esc(S.autoMatchOk) + '</span>'
					: '<span class="va-map-badge is-skip">' + esc(S.autoMatchNo) + '</span>';
			}
			paintStatus();

			sel.addEventListener('change', function () {
				csvState.mapping[idx] = sel.value;
				saveColMapEntry(normHeader(h), sel.value);
				paintStatus();
				updateMapSummary();
			});

			tdSel.appendChild(sel);
			tr.appendChild(tdCol);
			tr.appendChild(tdSample);
			tr.appendChild(tdSel);
			tr.appendChild(tdStatus);
			mapBody.appendChild(tr);
		});

		updateMapSummary();
		mapWrap.style.display = 'block';
	}

	async function analyzeSelectedFile() {
		var out = $('va_csv_msg');
		var f = csvFileEl && csvFileEl.files ? csvFileEl.files[0] : null;
		if (!f) {
			if (mapWrap) { mapWrap.style.display = 'none'; }
			csvState = { fileName: '', delim: ';', headers: [], dataRows: [], mapping: [] };
			return false;
		}
		var buf = await f.arrayBuffer();
		var text = decodeCsvBytes(buf);
		var delim = detectDelimiter(text);
		var matrix = parseCsvMatrix(text, delim);
		if (!matrix.length) {
			say(out, '❌ ' + S.noCsvRows, 'is-err');
			return false;
		}
		csvState.fileName = f.name;
		csvState.delim = delim;
		csvState.headers = matrix[0];
		csvState.dataRows = matrix.slice(1);
		csvState.mapping = csvState.headers.map(autoMatchHeader);
		if (analyzeBtn) { analyzeBtn.style.display = 'inline-block'; }
		if (viewImpBtn) { viewImpBtn.style.display = 'none'; viewImpBtn.href = '#'; }
		if (progWrap) { progWrap.style.display = 'none'; }
		if (progBar) { progBar.style.width = '0%'; progBar.classList.remove('is-done'); }
		renderMappingTable();
		say(out, '', '');
		return true;
	}

	if (csvFileEl) {
		csvFileEl.addEventListener('change', function () { analyzeSelectedFile(); });
	}
	if (analyzeBtn) {
		analyzeBtn.addEventListener('click', function () { analyzeSelectedFile(); });
	}
	if ($('va_csv_automatch')) {
		$('va_csv_automatch').addEventListener('click', function () {
			if (!csvState.headers.length) { return; }
			csvState.mapping = csvState.headers.map(autoMatchHeader);
			renderMappingTable();
		});
	}
	if ($('va_csv_skip_unknown')) {
		$('va_csv_skip_unknown').addEventListener('click', function () {
			if (!csvState.headers.length) { return; }
			csvState.mapping = csvState.mapping.map(function (m) { return m || ''; });
			renderMappingTable();
		});
	}

	function setImportProgress(done, total, stats, isDone) {
		if (!progWrap || !progBar || !progText) { return; }
		progWrap.style.display = 'block';
		var pct = isDone ? 100 : (total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0);
		progBar.style.width = pct + '%';
		if (isDone) { progBar.classList.add('is-done'); }
		else { progBar.classList.remove('is-done'); }
		progText.textContent =
			pct + '% · ' + S.processedLbl + ': ' + done.toLocaleString() + ' / ' + total.toLocaleString() + ' ' + S.rowsCount +
			' · ' + S.created_n + ': ' + stats.created +
			' · ' + S.updated_n + ': ' + stats.updated +
			(stats.skipped ? ' · ' + S.skipped_n + ': ' + stats.skipped : '') +
			' · ' + S.failed_n + ': ' + stats.failed;
	}

	if (impStop) {
		impStop.addEventListener('click', function () {
			importAbort = true;
			impStop.disabled = true;
		});
	}
	var imgFolderSel = $('va_csv_img_folder');
	var imgFolderCustom = $('va_csv_img_folder_custom');
	if (imgFolderSel && imgFolderCustom) {
		var syncFolderCustom = function () {
			imgFolderCustom.style.display = imgFolderSel.value === '__custom__' ? 'inline-block' : 'none';
		};
		imgFolderSel.addEventListener('change', syncFolderCustom);
		syncFolderCustom();
	}

	if (imp) {
		imp.addEventListener('click', async function () {
			var out = $('va_csv_msg');
			var f = csvFileEl && csvFileEl.files ? csvFileEl.files[0] : null;
			if (!f) { say(out, S.pickCsv, 'is-err'); return; }
			if (!csvState.headers.length || csvState.fileName !== f.name) {
				var ok = await analyzeSelectedFile();
				if (!ok) { return; }
			}
			if (!csvState.dataRows.length) { say(out, '❌ ' + S.noCsvRows, 'is-err'); return; }
			var hasMapped = csvState.mapping.some(function (k) { return !!k; });
			if (!hasMapped) { say(out, '❌ ' + S.noCsvMapped, 'is-err'); return; }

			var mappedRows = csvState.dataRows.map(function (rawRow) {
				var obj = {};
				for (var c = 0; c < csvState.mapping.length; c++) {
					var key = csvState.mapping[c];
					if (!key) { continue; }
					var val = rawRow[c] != null ? String(rawRow[c]).trim() : '';
					if (!val) { continue; }
					if (key === '__images' && obj[key]) { obj[key] += '|' + val; }
					else { obj[key] = val; }
				}
				return obj;
			}).filter(function (o) { return Object.keys(o).length > 0; });
			if (!mappedRows.length) { say(out, '❌ ' + S.noCsvRows, 'is-err'); return; }

			var hasImagesCol = csvState.mapping.indexOf('__images') !== -1;
			var batchSize = hasImagesCol ? 10 : 30;
			var mode = getCsvMode();
			var cm = $('va_csv_create_missing');
			var createMissing = cm && !cm.checked ? '0' : '1';
			var imgFolderEl = $('va_csv_img_folder');
			var imgCustomEl = $('va_csv_img_folder_custom');
			var imgFolder = '';
			if (imgFolderEl) {
				imgFolder = imgFolderEl.value === '__custom__' ? (imgCustomEl ? imgCustomEl.value.trim() : '') : imgFolderEl.value;
			}
			var noThumbsEl = $('va_csv_no_thumbs');
			var noThumbs = noThumbsEl ? (noThumbsEl.checked ? '1' : '0') : '0';
			var importToken = Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 8);

			importAbort = false;
			imp.disabled = true;
			if (impStop) { impStop.style.display = 'inline-block'; impStop.disabled = false; }
			if (viewImpBtn) { viewImpBtn.style.display = 'none'; viewImpBtn.href = '#'; }
			say(out, '⏳ ' + S.importing);

			var stats = { created: 0, updated: 0, skipped: 0, failed: 0, ids: [], errors: [], warnings: [], stopped: false, left: -1 };
			var total = mappedRows.length;
			var idx = 0;
			setImportProgress(0, total, stats, false);

			try {
				while (idx < total && !importAbort) {
					var curBatch = batchSize;
					var sent = false;
					while (!sent) {
						var slice = mappedRows.slice(idx, idx + curBatch);
						var fd = new FormData();
						fd.append('action', C.actions.import_batch);
						fd.append('nonce', C.nonce);
						fd.append('mode', mode);
						fd.append('create_missing', createMissing);
						fd.append('row_offset', String(idx));
						fd.append('import_token', importToken);
						fd.append('img_folder', imgFolder);
						fd.append('no_thumbs', noThumbs);
						fd.append('rows', JSON.stringify(slice));

						try {
							var t0 = Date.now();
							var resp = await fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: fd });
							if (!resp.ok) {
								if (curBatch > 2) {
									curBatch = Math.max(2, Math.floor(curBatch / 2));
									batchSize = curBatch;
									continue;
								}
								throw new Error('HTTP ' + resp.status);
							}
							var r = await resp.json();
							if (!r || !r.success) {
								throw new Error(r && r.data ? String(r.data) : 'Error');
							}
							var d = r.data || {};
							var elapsed = Date.now() - t0;
							if (!d.stopped) {
								if (elapsed < 1200) {
									batchSize = Math.min(hasImagesCol ? 25 : 60, curBatch + 5);
								} else if (elapsed > 10000) {
									batchSize = Math.max(4, Math.floor(curBatch / 2));
								} else {
									batchSize = curBatch;
								}
							}
							stats.created += Number(d.created || 0);
							stats.updated += Number(d.updated || 0);
							stats.skipped += Number(d.skipped || 0);
							stats.failed += Number(d.failed || 0);
							if (Array.isArray(d.ids)) {
								d.ids.forEach(function (nid) {
									nid = Number(nid);
									if (nid > 0 && stats.ids.indexOf(nid) === -1) { stats.ids.push(nid); }
								});
							}
							if (Array.isArray(d.errors)) { stats.errors = stats.errors.concat(d.errors).slice(0, 25); }
							if (Array.isArray(d.warnings)) { stats.warnings = stats.warnings.concat(d.warnings).slice(0, 25); }
							if (typeof d.left === 'number') { stats.left = d.left; }
							if (d.stopped) { stats.stopped = true; }
							idx += d.stopped && typeof d.processed === 'number' ? Math.max(0, Number(d.processed)) : slice.length;
							setImportProgress(idx, total, stats, !stats.stopped && idx >= total);
							sent = true;
							if (stats.stopped) { break; }
						} catch (batchErr) {
							if (curBatch > 2) {
								curBatch = Math.max(2, Math.floor(curBatch / 2));
								batchSize = curBatch;
								continue;
							}
							throw batchErr;
						}
					}
					if (stats.stopped) { break; }
				}
				if (!importAbort && !stats.stopped) {
					setImportProgress(total, total, stats, true);
				}
				if (viewImpBtn && stats.ids.length && C.importedUrl) {
					viewImpBtn.href = C.importedUrl + (C.importedUrl.indexOf('?') === -1 ? '?' : '&') + 'vahp_imp=' + encodeURIComponent(importToken);
					viewImpBtn.textContent = '📋 ' + S.viewImported + ' (' + stats.ids.length + ')';
					viewImpBtn.style.display = 'inline-block';
				}

				var parts = [
					stats.created + ' ' + S.created_n,
					stats.updated + ' ' + S.updated_n
				];
				if (stats.skipped) { parts.push(stats.skipped + ' ' + S.skipped_n); }
				parts.push(stats.failed + ' ' + S.failed_n);
				var h = (importAbort ? '🛑 ' + S.importStopped : '✅ ' + S.importDone) + ': ' + parts.join(', ');
				if (stats.stopped) { h += '<br>⚠️ ' + S.limit; }
				if (stats.warnings.length) {
					h += '<br><strong>' + esc(S.warningsLbl) + ':</strong>';
					stats.warnings.forEach(function (w) { h += '<br>• ' + esc(w); });
				}
				if (stats.errors.length) {
					h += '<br><strong>' + esc(S.errorsLbl) + ':</strong>';
					stats.errors.forEach(function (er) { h += '<br>• ' + esc(er); });
				}
				say(out, h, stats.failed ? 'is-err' : 'is-ok');
				if (stats.left >= 0 && $('va_left')) { $('va_left').textContent = stats.left; }
			} catch (err) {
				say(out, '❌ ' + esc(err && err.message ? err.message : S.netErr), 'is-err');
			}
			imp.disabled = false;
			if (impStop) { impStop.style.display = 'none'; }
		});
	}

	/* ---------- Пакетний експорт з прогрес-баром ---------- */
	var expProgWrap = $('va_exp_prog_wrap');
	var expProgBar = $('va_exp_prog_bar');
	var expProgText = $('va_exp_prog_text');
	var expStopBtn = $('va_exp_stop');

	function csvEscapeCell(val, delim) {
		var s = String(val == null ? '' : val);
		if (s.indexOf('"') !== -1 || s.indexOf(delim) !== -1 || s.indexOf('\n') !== -1 || s.indexOf('\r') !== -1) {
			return '"' + s.replace(/"/g, '""') + '"';
		}
		return s;
	}

	if (expStopBtn) {
		expStopBtn.addEventListener('click', function () {
			exportAbort = true;
			expStopBtn.disabled = true;
		});
	}

	Array.prototype.forEach.call(document.querySelectorAll('.va-exp-btn'), function (btn) {
		btn.addEventListener('click', async function () {
			var out = $('va_csv_msg');
			var sep = btn.getAttribute('data-sep') || ';';
			exportAbort = false;
			Array.prototype.forEach.call(document.querySelectorAll('.va-exp-btn'), function (b) { b.disabled = true; });
			if (expStopBtn) { expStopBtn.style.display = 'inline-block'; expStopBtn.disabled = false; }
			if (expProgWrap) { expProgWrap.style.display = 'block'; }
			if (expProgBar) { expProgBar.style.width = '0%'; }
			if (expProgText) { expProgText.textContent = S.exporting; }

			var allLines = [];
			var offset = 0;
			var limit = 200;
			var total = 0;

			try {
				while (!exportAbort) {
					var fd = new FormData();
					fd.append('action', C.actions.export_batch);
					fd.append('nonce', C.nonce);
					fd.append('offset', String(offset));
					fd.append('limit', String(limit));

					var r = await post(fd);
					if (!r || !r.success) {
						throw new Error(r && r.data ? String(r.data) : 'Error');
					}
					var d = r.data || {};
					if (offset === 0 && Array.isArray(d.headers) && d.headers.length) {
						allLines.push(d.headers.map(function (c) { return csvEscapeCell(c, sep); }).join(sep));
					}
					total = Number(d.total || 0);
					var rows = Array.isArray(d.rows) ? d.rows : [];
					for (var i = 0; i < rows.length; i++) {
						allLines.push(rows[i].map(function (c) { return csvEscapeCell(c, sep); }).join(sep));
					}
					offset = Number(d.next_offset || (offset + rows.length));
					var pct = total > 0 ? Math.min(100, Math.round((offset / total) * 100)) : 100;
					if (expProgBar) { expProgBar.style.width = pct + '%'; }
					if (expProgText) {
						expProgText.textContent = pct + '% · ' + S.exportedLbl + ': ' + offset.toLocaleString() + ' / ' + total.toLocaleString() + ' ' + S.rowsCount;
					}
					if (!d.has_more || !rows.length) { break; }
				}

				if (exportAbort) {
					say(out, '🛑 ' + S.exportStopped, 'is-err');
				} else {
					var csvContent = '\uFEFF' + allLines.join('\r\n');
					var blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
					var url = URL.createObjectURL(blob);
					var a = document.createElement('a');
					var today = new Date().toISOString().slice(0, 10);
					a.href = url;
					a.download = 'voice-add-hivepress-export-' + today + '.csv';
					document.body.appendChild(a);
					a.click();
					setTimeout(function () { URL.revokeObjectURL(url); a.remove(); }, 1000);
					say(out, '✅ ' + S.exportDone + ': ' + offset.toLocaleString() + ' ' + S.rowsCount, 'is-ok');
				}
			} catch (err) {
				say(out, '❌ ' + esc(err && err.message ? err.message : S.netErr), 'is-err');
			}
			Array.prototype.forEach.call(document.querySelectorAll('.va-exp-btn'), function (b) { b.disabled = false; });
			if (expStopBtn) { expStopBtn.style.display = 'none'; }
		});
	});

	/* ---------- Інструкції та друк ---------- */
	var go = $('va_go_instr');
	if (go) {
		go.addEventListener('click', function () {
			var el = $('va_instr');
			el.scrollIntoView({ behavior: 'smooth', block: 'start' });
			el.classList.add('is-flash'); setTimeout(function () { el.classList.remove('is-flash'); }, 1600);
		});
	}
	document.addEventListener('click', function (e) {
		var b = e.target.closest ? e.target.closest('.va-print') : null;
		if (!b) { return; }
		var sec = document.getElementById(b.getAttribute('data-target'));
		if (!sec) { return; }
		var clone = sec.cloneNode(true);
		Array.prototype.forEach.call(clone.querySelectorAll('.va-print'), function (n) { n.remove(); });
		var html = '<!doctype html><html><head><meta charset="utf-8"><title>' + esc(S.printTitle) + '</title><style>' +
			'body{font-family:Arial,sans-serif;padding:24px;color:#111;line-height:1.5}h3{margin-top:0}' +
			'table{border-collapse:collapse;width:100%}th,td{border:1px solid #999;padding:6px 8px;text-align:left;vertical-align:top}' +
			'pre{background:#f3f3f3;padding:10px;white-space:pre-wrap}code{background:#f3f3f3;padding:1px 4px}.va-muted{color:#555}</style></head><body>' +
			clone.innerHTML + '</body></html>';
		var f = document.createElement('iframe');
		f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
		document.body.appendChild(f);
		var doc = f.contentWindow.document;
		doc.open(); doc.write(html); doc.close();
		setTimeout(function () {
			f.contentWindow.focus(); f.contentWindow.print();
			setTimeout(function () { f.remove(); }, 1500);
		}, 250);
	});
})();
