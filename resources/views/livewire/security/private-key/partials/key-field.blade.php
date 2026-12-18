@php $reauthMethod = reauthenticationMethod(); @endphp
<div class="lg:col-span-2">
    <x-forms.input readonly id="fingerprint" :label="__('Fingerprint')" />
</div>
<div class="lg:col-span-2" x-data="{
    replacing: false,
    askPassword: false,
    password: '',
    revealed: '',
    revealing: false,
    revealRequest: 0,
    requiresCredential: @js(in_array($reauthMethod, ['password', 'totp'], true)),
    skipCredential: @js(hasRecentSensitiveConfirmation() || shouldSkipPasswordConfirmation()),
    reveal() {
        if (this.replacing || this.revealing) return;
        if (this.requiresCredential && !this.skipCredential && !this.password) {
            this.askPassword = true;
            return;
        }
        const sentPassword = this.password;
        this.revealing = true;
        const request = ++this.revealRequest;
        $wire.revealPrivateKey(sentPassword).then((key) => {
            if (request !== this.revealRequest) return;
            this.revealing = false;
            this.password = '';
            if (key && !this.replacing) {
                this.revealed = key;
                this.askPassword = false;
            } else if (!key && !sentPassword && this.requiresCredential) {
                this.skipCredential = false;
                this.askPassword = true;
            }
        }).catch(() => {
            if (request !== this.revealRequest) return;
            this.revealing = false;
            this.password = '';
        });
    },
    hide() {
        this.revealRequest++;
        this.revealing = false;
        this.revealed = '';
        this.askPassword = false;
        this.password = '';
        if (this.$refs.revealedKey) this.$refs.revealedKey.textContent = '';
    },
}" x-init="$wire.$on('privateKeyUpdated', () => { replacing = false })"
    x-on:livewire:navigating.document="hide()">
    <div class="mb-1.5 flex items-center justify-between gap-3">
        <label class="text-[13px] font-medium">{{ __('Private key') }}</label>
        @can('update', $private_key)
            <div class="flex items-center gap-3">
                <button type="button"
                    class="text-[11px] font-medium text-coollabs hover:underline disabled:cursor-not-allowed disabled:no-underline disabled:opacity-50 dark:text-brand-light"
                    x-on:click="revealed || askPassword ? hide() : reveal()"
                    x-bind:disabled="replacing"
                    x-text="revealed || askPassword ? @js(__('Hide key')) : @js(__('Show private key'))"></button>
                <button type="button"
                    class="text-[11px] font-medium text-coollabs hover:underline dark:text-brand-light"
                    x-on:click="replacing = !replacing; if (replacing) { hide() } else { $wire.set('newPrivateKey', '', false) }"
                    x-text="replacing ? @js(__('Cancel')) : @js(__('Replace key'))"></button>
            </div>
        @endcan
    </div>
    <p class="text-xs text-neutral-500 dark:text-fg-dim" x-show="!replacing && !revealed && !askPassword">
        {{ __('The private key is stored encrypted and is not shown. Use the public key and the fingerprint to identify it.') }}
    </p>
    @can('update', $private_key)
        <div x-cloak x-show="askPassword && !revealed" class="flex items-end gap-2">
            <div class="flex-1">
                <label for="{{ $this->getId() }}-reveal-password" class="text-[13px] font-medium">{{ $reauthMethod === 'totp' ? __('Two-factor code') : __('Enter your password to reveal the private key') }}</label>
                @if ($reauthMethod === 'totp')
                    <input type="text" class="w-full input" x-model="password" autocomplete="one-time-code"
                        inputmode="numeric" maxlength="10" x-on:keydown.enter.prevent="reveal()"
                        placeholder="{{ __('Enter the 6-digit code') }}" aria-label="{{ __('Two-factor code') }}">
                @else
                    <input id="{{ $this->getId() }}-reveal-password" type="password" class="w-full input" x-model="password" autocomplete="current-password"
                        x-on:keydown.enter.prevent="reveal()" placeholder="{{ __('Enter your password') }}">
                @endif
            </div>
            <x-forms.button type="button" x-on:click="reveal()" x-bind:disabled="!password || revealing">
                {{ __('Reveal') }}
            </x-forms.button>
        </div>
        <div x-cloak x-show="revealed">
            <pre x-ref="revealedKey" class="input h-auto! overflow-x-auto whitespace-pre font-mono text-xs" x-text="revealed"></pre>
        </div>
        <div x-cloak x-show="replacing" class="mt-2">
            <x-forms.textarea rows="10" id="newPrivateKey" monospace
                :placeholder="__('Paste the new private key. Leave empty to keep the stored key.')" />
        </div>
    @endcan
</div>
