/*
 * Drop Livewire responses for components that have already been destroyed
 * (issue #162).
 *
 * wire:navigate tears the old page down before it swaps in the new one: it
 * runs Alpine.destroyTree(document.body), which removes each element's own
 * x-data scope, and removing each wire:id destroys its Livewire component.
 * Destroying a component does not cancel its in-flight requests, though. When
 * a response lands afterwards (a lazy tab loading, a wire:model.live update,
 * a poll), Livewire still merges it and morphs its HTML into the torn-down
 * elements. The morph clones Alpine state from those elements, which no
 * longer hold their own scope, so every directive in the new markup runs
 * without it: Mary's tabs throw "selected is not defined", inputs "focused is
 * not defined", and a drawer's `open` resolves to window.open and throws
 * "Illegal invocation". The page being thrown away is the only casualty, but
 * each one logs an "Alpine Expression Error" warning and a thrown error, and
 * the stale effects (dispatches, redirects, toasts) still run.
 *
 * A component is destroyed once Component.cleanup() has removed it from its
 * root element. el.isConnected is not enough: teardown happens before the
 * swap, while the old elements are still in the document.
 */
const isDestroyed = component => !component?.el || component.el.__livewire !== component;

function installTeardownGuard() {
    const livewire = window.Livewire;

    if (typeof livewire.interceptRequest === 'function') {
        // Livewire 4: turn a destroyed component's payload into the
        // { skip: true, id } payload the server sends for an unchanged
        // reactive child. Livewire then resolves the message's action
        // promises and runs onSkipped and onFinish, with no snapshot merge,
        // effects or morph. Cancelling the message instead would reject those
        // promises, and Alpine reports a rejected `$wire.__lazyLoad()` from a
        // lazy placeholder as another "Alpine Expression Error".
        livewire.interceptRequest(({ request, onSuccess }) => {
            onSuccess(({ json }) => {
                const dead = new Set([...request.messages]
                    .filter(message => isDestroyed(message.component))
                    .map(message => message.component.id));
                if (!dead.size || !Array.isArray(json?.components)) return;
                json.components = json.components.map(payload => {
                    const id = payload.skip ? payload.id : JSON.parse(payload.snapshot).memo.id;

                    return dead.has(id) ? { skip: true, id } : payload;
                });
            });
        });

        return;
    }

    // Livewire 3 has no message cancellation. processEffects() fires the
    // "effects" hook with the response's effects object before the "effect"
    // listeners that morph the HTML, dispatch events and redirect, so emptying
    // it there skips all of them. The snapshot merge into the dead component
    // is harmless.
    livewire.hook('effects', (component, effects) => {
        if (!effects || !isDestroyed(component)) return;
        for (const key of Object.keys(effects)) delete effects[key];
    });
}

if (window.Livewire) installTeardownGuard();
else document.addEventListener('livewire:init', installTeardownGuard, { once: true });
