/* global document, fetch, URLSearchParams */

/** Refresh the retailer panel with an authorised order-specific request. */
document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-adwc-recheck]');
    if (!button || button.disabled) {
        return;
    }

    const panel = button.closest('[data-adwc-order]');
    const progress = panel.querySelector('[data-adwc-progress]');
    const input = panel.querySelector('[data-adwc-member]');
    const environment = panel.querySelector('[data-adwc-environment]');
    const member = input.value.trim();
    if (!member || (environment && !environment.value)) {
        progress.textContent = !member ? 'Enter a member ID.' : 'Choose the environment for this order.';
        (!member ? input : environment).focus();
        return;
    }

    const body = new URLSearchParams({
        action: 'adwc_recheck',
        order_id: button.dataset.order,
        nonce: button.dataset.nonce,
        member_id: member,
    });
    if (environment) {
        body.set('environment', environment.value);
        environment.disabled = true;
    }

    input.disabled = true;
    button.disabled = true;
    progress.textContent = 'Checking Airsoft Defence…';
    try {
        const response = await fetch(button.dataset.url, {
            method: 'POST',
            credentials: 'same-origin',
            body,
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.data?.message ?? 'Defence check failed. Try again.');
        }

        // The server escapes every value in the staff-only panel.
        panel.querySelector('[data-adwc-results]').innerHTML = result.data.html;
        input.value = result.data.reference;
        if (environment && result.data.environment) {
            environment.labels[0]?.remove();
            environment.remove();
        }
        progress.textContent = result.data.check_failed
            ? 'Defence check failed. See the result above.'
            : 'Check recorded.';
    } catch (error) {
        progress.textContent = error.message || 'Defence check failed. Try again.';
    } finally {
        button.disabled = false;
        input.disabled = false;
        if (environment) environment.disabled = false;
    }
});
