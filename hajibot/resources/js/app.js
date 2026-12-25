import Alpine from 'alpinejs';

window.Alpine = Alpine;

window.hbSafeStorageGet = function (key, fallback = null) {
    try {
        const v = window.localStorage.getItem(key);
        return v === null ? fallback : v;
    } catch {
        return fallback;
    }
};

window.hbSafeStorageSet = function (key, val) {
    try {
        window.localStorage.setItem(key, val);
    } catch {
        // Ignore private browsing / storage quota errors
    }
};

window.copyText = async function (text, btnEl = null) {
    let copied = false;
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
            copied = true;
        }
    } catch {
        copied = false;
    }

    if (!copied) {
        try {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            copied = document.execCommand('copy');
            document.body.removeChild(ta);
        } catch {
            copied = false;
        }
    }

    if (copied && btnEl) {
        if (!btnEl.dataset.hbOrigHtml) {
            btnEl.dataset.hbOrigHtml = btnEl.innerHTML;
        }
        if (btnEl._hbCopyTimer) {
            clearTimeout(btnEl._hbCopyTimer);
        }
        const labelSpan = btnEl.querySelector('[data-copy-label]');
        if (labelSpan) {
            if (!labelSpan.dataset.hbOrigText) {
                labelSpan.dataset.hbOrigText = labelSpan.textContent;
            }
            labelSpan.textContent = 'کپی شد!';
            btnEl._hbCopyTimer = setTimeout(() => {
                labelSpan.textContent = labelSpan.dataset.hbOrigText || 'کپی';
                btnEl._hbCopyTimer = null;
            }, 1600);
        } else {
            btnEl.textContent = 'کپی شد!';
            btnEl._hbCopyTimer = setTimeout(() => {
                btnEl.innerHTML = btnEl.dataset.hbOrigHtml;
                btnEl._hbCopyTimer = null;
            }, 1600);
        }
    }
};

// Delegated copy handler for `<button data-copy="...">` (eliminates inline JS string escaping risks)
document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-copy]');
    if (!btn) return;
    const text = btn.getAttribute('data-copy');
    if (text !== null) {
        window.copyText(text, btn);
    }
});

window.renderTgHtml = function (raw) {
    if (!raw) return '';
    let s = String(raw)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');

    const pairs = [
        ['b', 'strong class="font-bold"'],
        ['strong', 'strong class="font-bold"'],
        ['i', 'em class="italic"'],
        ['em', 'em class="italic"'],
        ['u', 'span class="underline"'],
        ['ins', 'span class="underline"'],
        ['s', 'span class="line-through opacity-80"'],
        ['strike', 'span class="line-through opacity-80"'],
        ['del', 'span class="line-through opacity-80"'],
        ['tg-spoiler', 'span class="px-1 rounded bg-slate-400/50 text-transparent hover:text-current transition cursor-pointer"'],
        ['blockquote', 'blockquote class="border-r-2 border-indigo-400 pr-2.5 my-1 opacity-90"'],
        ['code', 'code class="px-1.5 py-0.5 rounded bg-slate-200/80 text-indigo-800 dark:bg-white/15 dark:text-emerald-300 font-mono text-xs"'],
        ['pre', 'pre class="p-2.5 rounded-lg bg-slate-900 dark:bg-black/40 text-slate-100 font-mono text-xs overflow-x-auto my-1"'],
    ];
    for (const [tag, openHtml] of pairs) {
        const closeTag = openHtml.split(' ')[0];
        const re = new RegExp(`&lt;${tag}&gt;([\\s\\S]*?)&lt;\\/${tag}&gt;`, 'gi');
        s = s.replace(re, `<${openHtml}>$1</${closeTag}>`);
    }

    // Safe <a href="https?://|tg://"> rendering only (handles both raw `&` and pre-escaped `&amp;` without double-escaping; never allows javascript: or data:)
    s = s.replace(
        /&lt;a\s+href=(?:&quot;|&#0?39;|')((?:https?:\/\/|tg:\/\/)(?:&amp;|[^&"'<>\s])+)(?:&quot;|&#0?39;|')&gt;([\s\S]*?)&lt;\/a&gt;/gi,
        (_, rawHref, label) => {
            const safeHref = rawHref.replace(/&amp;amp;/gi, '&amp;');
            return `<a href="${safeHref}" target="_blank" rel="noopener noreferrer" class="underline decoration-dotted text-sky-600 dark:text-sky-300">${label}</a>`;
        }
    );

    return s.replace(/\n/g, '<br>');
};

Alpine.start();
