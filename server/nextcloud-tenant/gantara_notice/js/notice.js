/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Shows the platform notice (lib/Listener/BeforeTemplateRenderedListener.php) as a banner below
 * the header. Plain script, no build step. The text is set with textContent, never as HTML.
 */
(function () {
	'use strict'

	var STORAGE_KEY = 'gantara_notice_closed'
	var CLOSE = { en: 'Close', nl: 'Sluiten', fr: 'Fermer' }

	function read() {
		var el = document.getElementById('initial-state-gantara_notice-notice')
		if (!el || !el.value) {
			return null
		}
		try {
			// Initial state is base64 of UTF-8 JSON.
			var bytes = Uint8Array.from(atob(el.value), function (c) { return c.charCodeAt(0) })
			var notice = JSON.parse(new TextDecoder().decode(bytes))
			return notice && typeof notice.text === 'string' && notice.text ? notice : null
		} catch (e) {
			return null
		}
	}

	function closed(key) {
		try {
			return window.localStorage.getItem(STORAGE_KEY) === key
		} catch (e) {
			return false
		}
	}

	function show() {
		var notice = read()
		if (!notice || closed(notice.key) || document.getElementById('gantara-notice')) {
			return
		}
		var lang = (document.documentElement.lang || 'en').slice(0, 2).toLowerCase()

		var bar = document.createElement('div')
		bar.id = 'gantara-notice'
		bar.setAttribute('role', 'status')

		var text = document.createElement('span')
		text.className = 'gantara-notice__text'
		text.textContent = notice.text
		bar.appendChild(text)

		var close = document.createElement('button')
		close.type = 'button'
		close.className = 'gantara-notice__close'
		close.setAttribute('aria-label', CLOSE[lang] || CLOSE.en)
		close.title = CLOSE[lang] || CLOSE.en
		close.textContent = '×'
		close.addEventListener('click', function () {
			try {
				window.localStorage.setItem(STORAGE_KEY, notice.key)
			} catch (e) { /* private mode: closed for this page only */ }
			bar.remove()
		})
		bar.appendChild(close)

		document.body.appendChild(bar)
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', show)
	} else {
		show()
	}
})()
