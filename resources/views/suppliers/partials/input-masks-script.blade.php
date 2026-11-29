<script>
document.addEventListener('DOMContentLoaded', function () {
    function sanitizeNitValue(raw) {
        let val = String(raw || '').replace(/[^0-9.-]/g, '');
        val = val.replace(/^[.-]+/, '');

        const dashIdx = val.indexOf('-');
        if (dashIdx !== -1) {
            const head = val.slice(0, dashIdx).replace(/-/g, '').replace(/\.{2,}/g, '.');
            const tail = val.slice(dashIdx + 1).replace(/[^0-9]/g, '').slice(0, 1);
            val = head + '-' + tail;
        } else {
            val = val.replace(/\.{2,}/g, '.');
        }

        return val;
    }

    function sanitizePhoneValue(raw) {
        const str = String(raw || '');
        const hasPlus = str.trimStart().startsWith('+');
        const cleaned = str.replace(/[^0-9\s\-()]/g, '');
        return hasPlus ? ('+' + cleaned) : cleaned;
    }

    function sanitizeContactValue(raw) {
        return String(raw || '').replace(/[^\p{L}\s.'-]/gu, '');
    }

    function bindInputMask(elementId, sanitizer) {
        const el = document.getElementById(elementId);
        if (!el) return;

        el.addEventListener('input', function () {
            const clean = sanitizer(el.value);
            if (el.value !== clean) {
                el.value = clean;
            }
        });

        el.addEventListener('paste', function () {
            setTimeout(function () {
                const clean = sanitizer(el.value);
                if (el.value !== clean) {
                    el.value = clean;
                }
            }, 0);
        });
    }

    bindInputMask(@json($nitId ?? 'identification_number'), sanitizeNitValue);
    bindInputMask(@json($phoneId ?? 'phone'), sanitizePhoneValue);
    bindInputMask(@json($contactId ?? 'contact_name'), sanitizeContactValue);
});
</script>
