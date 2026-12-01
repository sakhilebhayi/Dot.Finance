/*
 * The account button shows the person's initials and is named "Account menu: <name>" by the shared header (dot-ui). Anyone who speaks
 * a visible label to a voice-control tool says the letters, and WCAG 2.5.3 wants those letters inside the accessible name. The shared
 * file is not edited here, so the host adds the visible letters to the end of the name as a word of their own (a parenthesis is ignored by checkers): "Account menu: Nomsa Dlamini, ND".
 */
document.querySelectorAll('.dh-account__btn[aria-label]').forEach((button) => {
    const letters = button.querySelector('.dh-avatar')?.textContent.trim();
    const name = button.getAttribute('aria-label');
    if (letters && !name.endsWith(`, ${letters}`)) button.setAttribute('aria-label', `${name}, ${letters}`);
});

/*
 * A table wrapper that overflows sideways can be reached and scrolled with the keyboard (WCAG 2.1.1). The table component already marks the
 * wrappers that are meant to scroll; this covers any other wrapper that happens to overflow at the current width (a long tie-out on a phone).
 */
const wrappers = document.querySelectorAll('.table-scroll, .fx-tablewrap');
const mark = (wrap) => {
    if (wrap.hasAttribute('tabindex') || wrap.scrollWidth <= wrap.clientWidth + 1) return;
    const caption = wrap.querySelector('caption')?.textContent.trim();
    wrap.setAttribute('tabindex', '0');
    wrap.setAttribute('role', 'region');
    if (caption) wrap.setAttribute('aria-label', caption);
};
wrappers.forEach(mark);
if ('ResizeObserver' in window) {
    const watcher = new ResizeObserver((entries) => entries.forEach((entry) => mark(entry.target)));
    wrappers.forEach((wrap) => watcher.observe(wrap));
}
