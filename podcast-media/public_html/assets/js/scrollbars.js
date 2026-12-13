/* VARO SOUND — единый Spotify-скроллбар с автоскрытием. */
(function () {
    'use strict';

    var SELECTOR = '.main-content, .library-list, .now-playing-panel, .modal-card, .settings-panes, .queue-popover, .search-history-panel, .track-list-view, .detail-table';
    var entries = new Map();
    var hideTimers = new WeakMap();
    var dragging = null;
    var observer = null;

    function makeTrack(element) {
        var track = document.createElement('div');
        track.className = 'custom-scrollbar-track';
        track.setAttribute('aria-hidden', 'true');
        var thumb = document.createElement('div');
        thumb.className = 'custom-scrollbar-thumb';
        track.appendChild(thumb);
        document.body.appendChild(track);

        var entry = { element: element, track: track, thumb: thumb, visible: false };
        entries.set(element, entry);

        thumb.addEventListener('pointerdown', function (event) {
            event.preventDefault();
            var maxScroll = Math.max(1, element.scrollHeight - element.clientHeight);
            var startY = event.clientY;
            var startScroll = element.scrollTop;
            var trackHeight = Math.max(1, track.clientHeight);
            var thumbHeight = thumb.getBoundingClientRect().height;
            var available = Math.max(1, trackHeight - thumbHeight);
            dragging = { entry: entry, startY: startY, startScroll: startScroll, maxScroll: maxScroll, available: available };
            thumb.classList.add('is-dragging');
            document.body.style.userSelect = 'none';
        });

        element.addEventListener('scroll', function () {
            update(entry);
            reveal(entry);
        }, { passive: true });

        element.addEventListener('mouseenter', function () {
            reveal(entry);
        });

        element.addEventListener('mousemove', function () {
            reveal(entry);
        }, { passive: true });

        element.addEventListener('mouseleave', function () {
            scheduleHide(entry);
        });

        update(entry);
        return entry;
    }

    function update(entry) {
        var el = entry.element;
        if (!el || !el.isConnected) {
            entry.hasOverflow = false;
            entry.track.classList.remove('is-visible');
            return;
        }
        var rect = el.getBoundingClientRect();
        var scrollHeight = el.scrollHeight;
        var clientHeight = el.clientHeight;
        var overflow = scrollHeight - clientHeight;
        var hidden = overflow <= 2 || rect.height <= 20 || rect.bottom < 0 || rect.top > window.innerHeight;

        if (hidden) {
            entry.hasOverflow = false;
            entry.track.classList.remove('is-visible');
            return;
        }

        entry.hasOverflow = true;
        var trackHeight = Math.max(24, rect.height - 4);
        var thumbHeight = Math.max(24, Math.round((clientHeight / scrollHeight) * trackHeight));
        thumbHeight = Math.min(trackHeight, thumbHeight);
        var ratio = overflow > 0 ? Math.min(1, Math.max(0, el.scrollTop / overflow)) : 0;
        var thumbTop = Math.round(ratio * (trackHeight - thumbHeight));

        entry.track.style.top = Math.round(rect.top + 2) + 'px';
        entry.track.style.right = Math.round(window.innerWidth - rect.right + 2) + 'px';
        entry.track.style.height = trackHeight + 'px';
        entry.thumb.style.height = thumbHeight + 'px';
        entry.thumb.style.transform = 'translateY(' + thumbTop + 'px)';
    }

    function reveal(entry) {
        if (!entry) return;
        update(entry);
        if (!entry.hasOverflow || !entry.element.isConnected) return;
        if (entry.track.classList.contains('is-visible')) {
            scheduleHide(entry);
            return;
        }
        entry.track.classList.add('is-visible');
        scheduleHide(entry);
    }

    function scheduleHide(entry) {
        window.clearTimeout(hideTimers.get(entry.element));
        hideTimers.set(entry.element, window.setTimeout(function () {
            if (dragging && dragging.entry === entry) return;
            entry.track.classList.remove('is-visible');
        }, 1500));
    }

    function bindAll(root) {
        (root || document).querySelectorAll(SELECTOR).forEach(function (el) {
            if (!entries.has(el)) makeTrack(el);
        });
    }

    function updateAll() {
        entries.forEach(function (entry) { update(entry); });
    }

    document.addEventListener('pointermove', function (event) {
        if (!dragging) return;
        var d = dragging;
        var delta = event.clientY - d.startY;
        var ratio = d.available > 0 ? delta / d.available : 0;
        d.entry.element.scrollTop = d.startScroll + ratio * d.maxScroll;
        update(d.entry);
        reveal(d.entry);
    });

    document.addEventListener('pointerup', function () {
        if (!dragging) return;
        dragging.entry.thumb.classList.remove('is-dragging');
        dragging = null;
        document.body.style.userSelect = '';
    });

    window.addEventListener('resize', updateAll);
    window.addEventListener('scroll', updateAll, true);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { bindAll(document); });
    } else {
        bindAll(document);
    }

    observer = new MutationObserver(function (mutations) {
        mutations.forEach(function (mutation) {
            if (mutation.type === 'childList') {
                bindAll(mutation.target);
            }
        });
        updateAll();
    });

    if (document.body) {
        observer.observe(document.body, { childList: true, subtree: true });
    }
})();
