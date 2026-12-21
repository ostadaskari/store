// Keep native touch scrolling and ordinary link clicks, add left-button mouse dragging.
document.querySelectorAll('#home-categories .sc-category-grid').forEach((scroller) => {
    let pointer = null;
    let startX = 0;
    let startScroll = 0;
    let dragging = false;
    let suppressClickUntil = 0;

    scroller.addEventListener('pointerdown', (event) => {
        if (event.pointerType !== 'mouse' || event.button !== 0 ||
            event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        if (scroller.scrollWidth <= scroller.clientWidth) return;
        pointer = event.pointerId;
        startX = event.clientX;
        startScroll = scroller.scrollLeft;
        dragging = false;
        suppressClickUntil = 0;
    });

    scroller.addEventListener('pointermove', (event) => {
        if (event.pointerId !== pointer) return;
        if ((event.buttons & 1) === 0) { finish(); return; }
        const distance = event.clientX - startX;
        if (!dragging && Math.abs(distance) < 6) return;
        if (!dragging) {
            dragging = true;
            scroller.classList.add('is-dragging');
            scroller.setPointerCapture(pointer);
        }
        event.preventDefault();
        // Modern browsers expose negative scrollLeft for RTL, using the same delta.
        scroller.scrollLeft = startScroll - distance;
    });

    function finish() {
        if (pointer === null) return;
        const releasedPointer = pointer;
        pointer = null;
        if (dragging) suppressClickUntil = performance.now() + 400;
        dragging = false;
        scroller.classList.remove('is-dragging');
        if (scroller.hasPointerCapture(releasedPointer)) {
            scroller.releasePointerCapture(releasedPointer);
        }
    }

    window.addEventListener('pointerup', (event) => {
        if (event.pointerId === pointer) finish();
    });
    window.addEventListener('pointercancel', (event) => {
        if (event.pointerId === pointer) finish();
    });
    window.addEventListener('blur', finish);
    scroller.addEventListener('lostpointercapture', finish);
    scroller.addEventListener('dragstart', (event) => event.preventDefault());
    scroller.addEventListener('click', (event) => {
        if (event.detail > 0 && performance.now() < suppressClickUntil) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
});
