<div>
    <form wire:submit="login" class="flex flex-col gap-3">
        @if ($server === null)
            <x-forms.listbox id="selectedServers" htmlId="{{ $this->getId() }}-selectedServers" label="{{ __('Servers') }}" required multiple searchable portal
                :placeholder="$serverOptions->isEmpty() ? 'No reachable server to log in to' : 'Select servers'"
                searchPlaceholder="Search servers…" :disabled="$serverOptions->isEmpty()"
                :options="$serverOptions->map(fn ($option) => ['value' => $option->uuid, 'label' => $option->name])->values()->all()" />
        @endif
        @if ($editRegistry === null)
            <x-forms.listbox id="provider" htmlId="{{ $this->getId() }}-provider" label="{{ __('Provider') }}" live portal :options="$providerOptions" />
        @endif
        @if ($preset['hint'])
            <p class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ $preset['hint'] }}</p>
        @endif
        <div class="grid gap-3 md:grid-cols-2">
            <x-forms.input id="registry" :label="__('Registry')" required :placeholder="$preset['placeholder']"
                :readonly="$editRegistry !== null || $preset['registry'] !== ''" />
            <x-forms.input id="username" label="{{ __('Username') }}" required />
        </div>
        @if ($provider === 'google')
            <x-forms.textarea id="password" :label="__('Service account JSON key')" rows="6" required monospace
                wire:key="registry-password-json" />
        @else
            <x-forms.input id="password" type="password" :label="__('Password or token')" required
                wire:key="registry-password-token" />
        @endif
        <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
            {{ __('Coolify does not save the token. Docker saves the login on the server in') }}
            <code>~/.docker/config.json</code>{{ __(', encoded but not encrypted.') }}
        </p>
        <div class="flex justify-end">
            <x-forms.button type="submit" defaultClass="button button-highlighted">
                {{ $editRegistry ? 'Update login' : 'Log in' }}
            </x-forms.button>
        </div>
    </form>
</div>
