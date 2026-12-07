/* global window, document, navigator, HTMLInputElement, URL, requestAnimationFrame, MutationObserver */

/**
 * The digital card is a profile URL. The path gives us a member UUID;
 * the optional checksum is metadata, never proof of a valid defence.
 */
function parseMemberQr(payload, host) {
    if (typeof payload !== 'string' || payload.length > 200) {
        return null;
    }
    if (!/^https:\/\/[^/?#]+\/players\//i.test(payload)) {
        return null;
    }
    let url;
    try {
        url = new URL(payload);
    } catch {
        return null;
    }
    if (url.protocol !== 'https:' || url.host !== host || url.username || url.password || url.hash) {
        return null;
    }

    const match = /^\/players\/([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\/?$/i.exec(url.pathname);
    const parameters = [...url.searchParams];
    const validQuery = parameters.length === 0 || (
        parameters.length === 1
        && parameters[0][0] === 'checksum'
        && /^[a-f0-9]{32}$/i.test(parameters[0][1])
    );
    return match && validQuery ? match[1].toLowerCase() : null;
}

if (typeof module === 'object' && module.exports) {
    module.exports = { parseMemberQr };
} else {
    initializeCheckout(window.adwcScannerSettings);
}

/** Add branding and the optional camera control to either WooCommerce checkout. */
function initializeCheckout(settings) {
    if (!settings) {
        return;
    }

    const selector = 'input[data-adwc-member-id], input[id="adwc_member_id"], '
        + 'input[id$="airsoft-defence/member-id"], input[name="airsoft-defence/member-id"]';
    const attached = new Map();
    let activeDialog;
    let decoderPromise;
    let queued = false;
    let scannedMember = '';

    /** Load only the bundled reader, and point its WASM loader at this plugin. */
    function loadFallback() {
        if (!decoderPromise) {
            decoderPromise = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = settings.decoder;
                script.onload = () => {
                    const reader = window.ZXingWASM;
                    if (!reader) {
                        reject(new Error('The QR reader could not load.'));
                        return;
                    }
                    reader.setZXingModuleOverrides({ locateFile: () => settings.wasm });
                    resolve(reader);
                };
                script.onerror = () => reject(new Error('The QR reader could not load.'));
                document.head.append(script);
            }).catch((error) => {
                decoderPromise = undefined;
                throw error;
            });
        }
        return decoderPromise;
    }

    /** Submit a value through the native input and notify WooCommerce's controlled fields. */
    function setMemberValue(input, value) {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    async function openScanner(input, button, help, onScan) {
        if (activeDialog) {
            activeDialog.close();
        }
        const dialog = document.createElement('dialog');
        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || !dialog.showModal) {
            help.textContent = 'Camera scanning is unavailable on this device. Enter your member ID instead.';
            return;
        }

        dialog.className = 'adwc-scanner';
        dialog.setAttribute('aria-label', 'Scan Airsoft Defence member QR code');
        const heading = document.createElement('h2');
        heading.textContent = 'Scan your member code';
        const video = document.createElement('video');
        video.muted = true;
        video.playsInline = true;
        const status = document.createElement('p');
        status.setAttribute('role', 'status');
        status.textContent = 'Allow camera access to scan your code.';
        const close = document.createElement('button');
        close.type = 'button';
        close.textContent = 'Enter member ID instead';
        dialog.append(heading, video, status, close);
        document.body.append(dialog);

        let stream;
        let stopped = false;
        let scanned = false;
        dialog.addEventListener('close', () => {
            stopped = true;
            stream?.getTracks().forEach((track) => track.stop());
            dialog.remove();
            if (activeDialog === dialog) {
                activeDialog = undefined;
            }
            if (scanned) {
                requestAnimationFrame(() => document.querySelector('.adwc-member-manual:not([hidden])')?.focus());
            } else {
                button.focus();
            }
        });
        close.addEventListener('click', () => dialog.close());
        activeDialog = dialog;
        dialog.showModal();

        try {
            stream = await navigator.mediaDevices.getUserMedia({
                audio: false,
                video: { facingMode: { ideal: 'environment' } },
            });
            if (stopped) {
                stream.getTracks().forEach((track) => track.stop());
                return;
            }
            video.srcObject = stream;
            await video.play();
            status.textContent = 'Hold your Airsoft Defence member code inside the camera view.';

            let detector;
            try {
                if (window.BarcodeDetector
                    && (await window.BarcodeDetector.getSupportedFormats()).includes('qr_code')) {
                    detector = new window.BarcodeDetector({ formats: ['qr_code'] });
                }
            } catch {
                // The locally bundled decoder covers unsupported native scanners.
            }

            const canvas = document.createElement('canvas');
            const context = canvas.getContext('2d', { willReadFrequently: true });
            while (!stopped && input.isConnected) {
                let values;
                if (detector) {
                    try {
                        values = (await detector.detect(video)).map((code) => code.rawValue);
                    } catch {
                        detector = undefined;
                    }
                }
                if (!values) {
                    const reader = await loadFallback();
                    if (stopped) {
                        return;
                    }
                    if (!context) {
                        throw new Error('No camera image decoder.');
                    }
                    canvas.width = Math.min(video.videoWidth, 800);
                    canvas.height = Math.round(video.videoHeight * canvas.width / video.videoWidth);
                    if (!canvas.width || !canvas.height) {
                        await new Promise((resolve) => setTimeout(resolve, 125));
                        continue;
                    }
                    context.drawImage(video, 0, 0, canvas.width, canvas.height);
                    const pixels = context.getImageData(0, 0, canvas.width, canvas.height);
                    const results = await reader.readBarcodesFromImageData(pixels, {
                        formats: ['QRCode'], maxNumberOfSymbols: 1,
                    });
                    values = results.map((code) => code.text);
                }
                if (stopped || !input.isConnected) {
                    break;
                }

                for (const value of values) {
                    const member = parseMemberQr(value, settings.host);
                    if (member) {
                        onScan(member);
                        scanned = true;
                        dialog.close();
                        return;
                    }
                    status.textContent = 'That code is not an Airsoft Defence member card for this store. Try another code.';
                }
                await new Promise((resolve) => setTimeout(resolve, 125));
            }
            if (!stopped) {
                dialog.close();
            }
        } catch {
            if (!stopped) {
                dialog.close();
                help.textContent = 'Camera scanning is unavailable. Enter your member ID instead.';
            }
        }
    }

    /** Reattach the decorations WooCommerce can remove in a checkout rerender. */
    function addControls() {
        for (const [input, decoration] of attached) {
            if (!input.isConnected || !decoration.wrapper.contains(input)) {
                decoration.brand.remove();
                decoration.controls?.actions.remove();
                decoration.wrapper.classList.remove('adwc-member-entry--scanned');
                attached.delete(input);
            }
        }

        document.querySelectorAll(selector).forEach((input) => {
            let decoration = attached.get(input);
            if (!decoration) {
                const wrapper = input.closest('.wc-block-components-text-input, .form-row') ?? input;
                const brand = document.createElement('span');
                brand.className = 'adwc-brand adwc-brand--checkout';
                brand.setAttribute('aria-hidden', 'true');
                const controls = settings.qr ? createScannerControls(input, wrapper) : null;
                decoration = { wrapper, brand, controls };
                attached.set(input, decoration);
                // A checkout refresh can replace the input with an empty field.
                if (controls && scannedMember && !input.value) {
                    setMemberValue(input, scannedMember);
                }
            }

            // Keep the logo outside WooCommerce's floating label and input wrapper.
            const { brand, controls, wrapper } = decoration;
            const actions = controls?.actions;
            if (wrapper.previousElementSibling !== brand) {
                wrapper.before(brand);
            }
            if (actions && wrapper.nextElementSibling !== actions) {
                wrapper.after(actions);
            }
            controls?.sync();
        });
    }

    /** Keep the original input in the form while presenting a readable scan confirmation. */
    function createScannerControls(input, wrapper) {
        const actions = document.createElement('div');
        actions.className = 'adwc-scan-actions';
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = 'Scan my QR code';
        const help = document.createElement('span');
        help.setAttribute('role', 'status');
        const manual = document.createElement('button');
        manual.type = 'button';
        manual.className = 'adwc-member-manual';
        manual.textContent = 'Enter member ID instead';
        manual.hidden = true;
        actions.append(button, help, manual);

        function sync() {
            const hasScan = scannedMember !== '' && input.value === scannedMember;
            wrapper.classList.toggle('adwc-member-entry--scanned', hasScan);
            button.hidden = hasScan;
            manual.hidden = !hasScan;
            if (hasScan && help.textContent !== 'Member QR scanned') {
                help.textContent = 'Member QR scanned';
            } else if (!hasScan && help.textContent === 'Member QR scanned') {
                help.textContent = '';
            }
        }

        button.addEventListener('click', () => void openScanner(input, button, help, (member) => {
            scannedMember = member;
            wrapper.classList.add('adwc-member-entry--scanned');
            setMemberValue(input, member);
            sync();
        }));
        manual.addEventListener('click', () => {
            scannedMember = '';
            setMemberValue(input, '');
            sync();
            requestAnimationFrame(() => {
                const field = input.isConnected ? input : document.querySelector(selector);
                field?.focus();
            });
        });
        input.addEventListener('input', sync);
        return { actions, sync };
    }

    addControls();
    new MutationObserver(() => {
        if (!queued) {
            queued = true;
            requestAnimationFrame(() => {
                queued = false;
                addControls();
            });
        }
    }).observe(document.body, { childList: true, subtree: true });
    window.addEventListener('pagehide', () => activeDialog?.close());
}
