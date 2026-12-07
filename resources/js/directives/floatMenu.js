/**
 * A row's popover menu inside a scrolling table: `absolute` would be cut by the table's overflow box
 * (a list of one or two rows hides most of the menu), so the menu is pinned to the viewport under the
 * button that opened it — the element just before it — and follows it on scroll and resize. It opens
 * upwards when there is no room below.
 */
const place = (el) => {
    const anchor = el.previousElementSibling;
    if (!anchor) return;
    const a = anchor.getBoundingClientRect();
    const w = el.offsetWidth;
    const h = el.offsetHeight;
    const gap = 4;
    const top = a.bottom + gap + h > window.innerHeight - 8 && a.top - gap - h > 8 ? a.top - gap - h : a.bottom + gap;
    // Opens towards the middle of the page: from the button's start edge in RTL, its end edge in LTR.
    const rtl = getComputedStyle(el).direction === 'rtl';
    const left = Math.min(Math.max(rtl ? a.left : a.right - w, 8), Math.max(window.innerWidth - w - 8, 8));
    Object.assign(el.style, { position: 'fixed', top: `${top}px`, left: `${left}px`, right: 'auto', bottom: 'auto' });
};

export const vFloatMenu = {
    mounted(el) {
        el._floatMenu = () => place(el);
        place(el);
        window.addEventListener('scroll', el._floatMenu, true);
        window.addEventListener('resize', el._floatMenu);
    },
    updated: place,
    unmounted(el) {
        window.removeEventListener('scroll', el._floatMenu, true);
        window.removeEventListener('resize', el._floatMenu);
    },
};
