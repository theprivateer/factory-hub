/**
 * Sends only one of the forms inside a [data-send-once], once, however often their buttons are pressed. The buttons stay
 * as they are, since disabling one would drop the focus.
 */
export function sendOnce() {
    const sent = new WeakSet();

    document.addEventListener('submit', (event) => {
        const forms = event.target.closest('[data-send-once]');

        if (!forms) {
            return;
        }

        if (sent.has(forms)) {
            event.preventDefault();
        }

        sent.add(forms);
    });

    // Back can bring the page back as it was left, with its forms sent and what they'd send used up. Ask for it again.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && document.querySelector('[data-send-once]')) {
            window.location.reload();
        }
    });
}
