---
name: monkeyslegion-live-component
description: Add or change a MonkeysLegion Live component, its server-rendered view, and its interaction tests.
---

# Add a Live component

1. Inspect `composer.lock` for `monkeyscloud/monkeyslegion-live` and copy the conventions of a working component and layout in this app. If Live is not installed, propose adding a compatible version rather than adding a parallel JavaScript stack or silently changing dependencies.
2. Create `app/Live/Counter.php` and `resources/views/live/counter.ml.php` (or match the installed version's view convention). If `php vendor/bin/ml list` exposes `make:live`, use `php vendor/bin/ml make:live Counter` for a scaffold in an unused slot. A minimal component in `App\Live` looks like this:

   ```php
   use MonkeysLegion\Live\Attributes\{Action, State};
   use MonkeysLegion\Live\LiveComponent;

   final class Counter extends LiveComponent
   {
       #[State] public int $count = 0;

       #[Action]
       public function increment(): void
       {
           ++$this->count;
       }

       public function render(): string
       {
           return $this->view('live.counter');
       }
   }
   ```

3. Give the view a single root, escaped output (`{{ $count }}`), and a `<button type="button" ml:click="increment">Increment</button>`. Embed with `@live(App\Live\Counter::class)` and ensure the shared layout emits `@liveScripts` once. Use the app's existing session, CSRF, and CSP setup; do not turn them off to make a round trip pass.
4. Use `#[State]` only for state that may be sent to the browser. Treat model bindings and action arguments as untrusted: validate input and re-check current authorization for each sensitive `#[Action]`. Reload records through a user- or tenant-scoped service; don't trust a hydrated owner ID or expose secrets in state. Keep business writes out of `render()`.
5. Unit-test the action or its service. Exercise the page and at least one real Live request in the app's HTTP/browser suite: assert initial render and updated DOM/state, and cover invalid/unauthorized actions (no state-changing side effect) and missing CSRF on mutations. If the project has no Live browser harness, run the PHP tests and verify the interaction manually in a local browser; report which checks were manual.
