/**
 * Copy text without the clipboard API, by selecting it in a hidden field. Gives whether it worked.
 */
function copyWithField(text) {
    const field = document.createElement('textarea');

    field.value = text;
    field.readOnly = true;
    field.setAttribute('aria-hidden', 'true');
    field.style.cssText = 'position: fixed; top: 0; left: 0; opacity: 0;';
    document.body.append(field);
    field.select();

    try {
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        field.remove();
    }
}

/**
 * Browsers offer the clipboard API only on https and localhost, and it can refuse.
 */
async function copyText(text) {
    try {
        await navigator.clipboard.writeText(text);

        return true;
    } catch {
        return copyWithField(text);
    }
}

document.addEventListener('alpine:init', () => {
    // <x-copy-button>
    window.Alpine.data('copyButton', (messages) => ({
        copied: false,
        failed: false,
        message: '',
        timer: null,

        async copy(button) {
            clearTimeout(this.timer);
            this.message = '';

            const copied = await copyText(this.$refs.text.textContent.trim());

            // The hidden field takes the focus.
            button.focus({ preventScroll: true });

            this.copied = copied;
            this.failed = !copied;
            this.message = copied ? messages.copied : messages.failed;

            if (copied) {
                this.timer = setTimeout(() => {
                    this.copied = false;
                    this.message = '';
                }, 2000);
            } else {
                window.getSelection().selectAllChildren(this.$refs.text);
            }
        },

        destroy() {
            clearTimeout(this.timer);
        },
    }));
});
