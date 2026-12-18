@php
    $rowScope = $isSharedVariable ? 'shared' : (data_get($env, 'is_preview') ? 'preview' : 'production');
    $rowScopeLabel = $isSharedVariable ? str($type)->headline() : ($rowScope === 'preview' ? __('Preview') : __('Production'));
    $canUpdate = auth()->user()?->can('update', $this->env) ?? false;
    $canEditValue = $canUpdate && !$isLocked && !$isDisabled && !$isValueHidden;
    $showValueType = !$is_redis_credential && !$isMagicVariable;
    $showInterpolation = !$is_redis_credential && !$isMagicVariable && !$isSharedVariable;
    $showBuildtime = !$is_redis_credential && !$isMagicVariable && !$isSharedVariable;
    $showRuntime = !$is_redis_credential && !$isMagicVariable && !$isSharedVariable;
@endphp
<div class="env-table-item" data-env-key="{{ $env->key }}"
    @if ($isSharedVariable) :style="`order: ${sharedSort === 'alphabetical' ? {{ $tableAlphabeticalOrder }} : {{ $tableCreationOrder }}}`" @endif
    x-show="(typeof envFilter === 'undefined' || envFilter === 'all' || envFilter === '{{ $rowScope }}')
        && (typeof sharedSearch === 'undefined' || @js(mb_strtolower($env->key . ' ' . ($comment ?? '') . ' ' . $rowScopeLabel)).includes(sharedSearch.trim().toLowerCase()))">
    <div class="data-table-row {{ $isSharedVariable ? 'env-table-grid-shared' : 'env-table-grid' }} {{ ! $isSharedVariable && ! $showEnvironmentType ? 'env-table-grid-no-type' : '' }}">
        <div class="flex min-w-0 items-center gap-2">
            @if ($isLocked)
                <svg class="size-3.5 shrink-0 text-neutral-400 dark:text-fg-faint" viewBox="0 0 24 24"
                    xmlns="http://www.w3.org/2000/svg">
                    <g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
                        stroke-width="2">
                        <path d="M5 13a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-6z" />
                        <path d="M11 16a1 1 0 1 0 2 0a1 1 0 0 0-2 0m-3-5V7a4 4 0 1 1 8 0v4" />
                    </g>
                </svg>
            @endif
            <button type="button" data-env-name-trigger
                class="env-key-label min-w-0 truncate text-left font-mono text-[13px] text-black dark:text-fg"
                title="{{ $env->key }}"
                @click="$el.closest('.data-table-row').querySelector('[data-env-settings-trigger]').click()">
                {{ $env->key }}
            </button>
            @if (! $isSharedVariable && filled($comment))
                <x-helper :helper="e($comment)" />
            @endif
            @if ($is_really_required)
                <span class="table-badge table-badge-danger shrink-0">{{ __('Required') }}</span>
            @endif
            @if ($composeInfo)
                <span class="table-badge shrink-0"
                    title="Used by Compose services: {{ implode(', ', $composeInfo['services']) }}">{{ __('Used by Compose') }}</span>
            @endif
        </div>
        @if (! $isSharedVariable)
            @if ($isMagicVariable)
                <span class="env-managed-desktop data-table-cell-check">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2"
                        stroke="currentColor" class="size-4">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                    </svg>
                </span>
            @else
                <span class="env-managed-desktop data-table-cell-dash">-</span>
            @endif
        @endif
        @if ($showEnvironmentType)
            <div class="env-type-desktop text-[13px] text-neutral-500 dark:text-fg-dim">{{ $rowScopeLabel }}</div>
        @endif
        @if ($isSharedVariable)
            <div class="min-w-0 truncate text-[13px] text-neutral-500 dark:text-fg-dim"
                @if ($comment) title="{{ $comment }}" @endif>
                {{ $comment ?: '-' }}
            </div>
        @endif
        @if ($isSharedVariable)
            @if ($is_multiline)
                <span class="data-table-cell-check">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2"
                        stroke="currentColor" class="size-4">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                    </svg>
                </span>
            @else
                <span class="data-table-cell-dash">-</span>
            @endif
        @else
            @foreach ([$is_literal, $is_multiline, $is_buildtime && !$is_redis_credential, $is_runtime && !$is_redis_credential] as $flag)
                @if ($flag)
                    <span class="data-table-cell-check">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2"
                            stroke="currentColor" class="size-4">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                        </svg>
                    </span>
                @else
                    <span class="data-table-cell-dash">-</span>
                @endif
            @endforeach
        @endif
        <div class="flex items-center justify-end gap-0.5 justify-self-end">
            @if ($this->connectLink)
                <a href="{{ $this->connectLink }}" class="icon-button shrink-0"
                    title="Connect {{ $key }} to resources" aria-label="Connect {{ $key }} to resources">
                    <x-reicon name="link" class="size-3.5" />
                </a>
            @endif
            @if (! $isLocked && ! $isValueHidden)
                {{-- Copying needs a recent re-authentication; without one, open the editor to confirm. --}}
                <button type="button" title="{{ __('Copy value') }}" aria-label="{{ __('Copy value') }}"
                    class="icon-button group shrink-0" data-env-copy-value x-data="copyButton"
                    @click="const copiedValue = await $wire.copyValue();
                        if (copiedValue !== null && copiedValue !== undefined) {
                            copy(copiedValue);
                        } else if ($wire.sensitiveConfirmationRequired) {
                            $el.closest('.data-table-row').querySelector('[data-env-settings-trigger]').click();
                        } else {
                            copy(null);
                        }">
                    <span class="inline-flex transition-transform duration-150 ease-out group-active:scale-75">
                        <x-reicon name="copy" x-show="!copied" class="size-3.5" />
                        <x-reicon name="check" x-cloak x-show="copied" class="size-3.5 text-success"
                            x-transition:enter="transition-transform duration-200 ease-out"
                            x-transition:enter-start="scale-50" x-transition:enter-end="scale-100" />
                    </span>
                </button>
            @endif
            {{-- Open modal immediately (Alpine); decrypt value in a follow-up Livewire request. --}}
            <x-modal-input :title="__('Edit environment variable')" :closeOutside="false" :wireIgnore="false"
                wireOpen="editorOpen"
                @environment-variable-updated.window="if ($event.detail.envId === {{ (int) $env->id }}) modalOpen = false">
                <x-slot:content>
                    <button type="button" wire:click="loadValues" data-env-settings-trigger class="icon-button shrink-0"
                        title="{{ __('Edit environment variable') }}" aria-label="{{ __('Edit environment variable') }}">
                        <x-reicon name="settings" class="size-3.5" />
                    </button>
                </x-slot:content>

                <form wire:submit="submit" class="flex w-full flex-col gap-4"
                    x-data="{ isMultiline: $wire.entangle('is_multiline') }">
                    <div class="grid items-end gap-4 sm:grid-cols-2">
                        <x-forms.input id="key" :label="__('Name')" :required="$is_redis_credential"
                            :disabled="!$canEditValue || $is_redis_credential || $composeInfo !== null" />
                        <x-forms.input id="comment" :label="__('Comment')" :placeholder="__('Optional note')"
                            :helper="__('Add a note to document what this environment variable is used for.')" maxlength="256"
                            :disabled="!$canUpdate" />
                    </div>

                    <div>
                        @if ($isValueHidden)
                            <div class="w-full">
                                <label for="{{ $this->getId() }}-hidden-value" class="mb-1 flex items-center gap-1 text-sm font-medium">{{ __('Value') }}</label>
                                <input id="{{ $this->getId() }}-hidden-value" disabled type="text" value="{{ __('Hidden (only admins can view)') }}"
                                    class="input w-full italic !text-neutral-500 dark:!text-neutral-500" />
                            </div>
                        @elseif ($isLocked)
                            <div class="w-full">
                                <label class="mb-1 flex items-center gap-1 text-sm font-medium">{{ __('Value') }}</label>
                                <input disabled type="text" value="{{ __('Hidden after locking') }}"
                                    class="input w-full italic !text-neutral-500 dark:!text-neutral-500" />
                            </div>
                            <x-forms.input id="newLockedValue" type="password" :label="__('Value')" :copyable="false"
                                :placeholder="__('Hidden after locking. Enter a new value to replace it.')"
                                :helper="__('The locked value cannot be shown. Leave this empty to keep it.')"
                                :disabled="!$canUpdate || $isDisabled" />
                        @elseif ($sensitiveConfirmationRequired && !$valuesLoaded)
                            <div class="w-full" wire:key="env-show-value-confirm-{{ $env->id }}">
                                <label class="mb-1 flex items-center gap-1 text-sm font-medium">{{ __('Value') }}</label>
                                <x-sensitive-confirmation action="confirmSensitiveAccess"
                                    :message="__('Confirm your identity to view or copy this value. You will not be asked again for :minutes minutes.', ['minutes' => \App\Support\Reauthentication::windowMinutes()])" />
                            </div>
                        @else
                            {{-- Multiline: same shell while loading/loaded to avoid layout jump. --}}
                            <div x-show="isMultiline" x-cloak wire:key="env-show-value-multiline-{{ $env->id }}"
                                class="w-full">
                                <label class="mb-1 flex items-center gap-1 text-sm font-medium">
                                    {{ __('Value') }}
                                    @if ($is_redis_credential)
                                        <x-highlighted text="*" />
                                    @endif
                                </label>
                                @if (!$valuesLoaded)
                                    <div class="input flex min-h-24 w-full items-start py-2 text-neutral-500 dark:text-fg-dim"
                                        aria-busy="true">
                                        <x-loading :text="__('Loading value...')" />
                                    </div>
                                @else
                                    <x-forms.textarea id="value" aria-label="Value" class="font-sans" :required="$is_redis_credential"
                                        :disabled="!$canEditValue" spellcheck />
                                @endif
                            </div>

                            {{-- Single-line: keep one label + control shell so label/input gap never changes. --}}
                            <div x-show="!isMultiline" class="w-full"
                                wire:key="env-show-value-single-{{ $env->id }}">
                                <label class="mb-1 flex items-center gap-1 text-sm font-medium">
                                    {{ __('Value') }}
                                    @if ($is_redis_credential)
                                        <x-highlighted text="*" />
                                    @endif
                                </label>
                                <div class="relative">
                                    @if (!$valuesLoaded)
                                        <x-forms.input loading :loadingText="__('Loading value...')"
                                            defaultClass="input input-with-password-toggle" />
                                    @else
                                        <x-forms.env-var-input id="value" aria-label="Value" type="password"
                                            canGate="manageEnvironment" :canResource="$this->resource"
                                            :required="$is_redis_credential" :disabled="!$canEditValue"
                                            :placeholder="$composeInfo['default'] ?? null"
                                            :availableVars="$isSharedVariable ? [] : $this->availableSharedVariables"
                                            :hasVaultSource="$this->hasSecretManagerSource()"
                                            :projectUuid="$this->sharedVariableScopes['project']?->uuid"
                                            :environmentUuid="$this->sharedVariableScopes['environment']?->uuid"
                                            :serverUuid="$this->sharedVariableScopes['server']?->uuid" />
                                    @endif
                                </div>
                            </div>
                        @endif
                        {{-- Keep tip mounted during value load so layout does not jump when decrypt finishes. --}}
                        @if (!$isSharedVariable && !$isValueHidden && !$isLocked)
                            <div x-cloak x-show="!isMultiline" wire:key="env-show-value-tip-{{ $env->id }}"
                                class="mt-1.5 text-xs text-neutral-500 dark:text-fg-faint">
                                {{ __('Tip: Type') }} <span
                                    class="font-mono text-coollabs dark:text-brand-light">{{ '{{' }}</span> {{ __('to reference a shared environment variable') }}
                            </div>
                        @endif
                    </div>

                    @if ($legacyEscapingChangesValue)
                        <x-callout type="warning" :title="__('Old escaping')">
                            {{ __('This variable was saved before Coolify passed exact values, so the container gets a changed value (for example, with extra backslashes or quotes). To pass the exact value, delete this variable and add it again, then restart. If a database already uses this value as a password, update the password in the database too.') }}
                        </x-callout>
                    @endif

                    @if ($is_shared)
                        <x-forms.input disabled type="password" id="real_value" :label="__('Resolved value')" />
                    @endif
                    @if ($composeInfo)
                        <x-callout type="info" :title="__('Used by Docker Compose')">
                            Used by: {{ implode(', ', $composeInfo['services']) }}.
                            @if ($composeInfo['default'] !== null)
                                {{ __('Compose default:') }} <span class="font-mono">{{ $composeInfo['default'] }}</span>.
                            @endif
                            @if ($composeInfo['default'] !== null && !$composeInfo['required'] && $canEditValue && !$isLocked)
                                <x-forms.button type="button" wire:click="useComposeDefault">
                                    {{ __('Use Compose default') }}
                                </x-forms.button>
                            @endif
                            @if ($composeInfo['required'])
                                {{ __('Compose requires this variable to have a value.') }}
                            @endif
                        </x-callout>
                    @endif

                    @if ($showValueType || $showInterpolation || $showBuildtime || $showRuntime)
                        <div
                            class="grid gap-4 border-t border-neutral-200 pt-4 dark:border-white/[0.07] sm:grid-cols-2">
                            @if ($showValueType)
                                <x-forms.listbox id="is_multiline" htmlId="{{ $this->getId() }}-is_multiline" :label="__('Value type')" :live="true" :options="[
                                    ['value' => false, 'label' => __('Single line')],
                                    ['value' => true, 'label' => __('Multiline')],
                                ]"
                                    :disabled="! $canUpdate" />
                            @endif
                            @if ($showInterpolation)
                                <x-forms.listbox id="is_literal" htmlId="{{ $this->getId() }}-is_literal" :label="__('Interpolation')" :options="[
                                    ['value' => false, 'label' => __('Interpolate $VARIABLES')],
                                    ['value' => true, 'label' => __('Literal (keep $ characters as-is)')],
                                ]"
                                    :helper="__('Literal means $VARIABLES in the value is kept as the actual characters \'$VARIABLES\' instead of being resolved from another variable. Useful when your value contains a $ sign.')"
                                    :disabled="! $canUpdate" />
                            @endif
                            @if ($showBuildtime)
                                <x-forms.listbox id="is_buildtime" htmlId="{{ $this->getId() }}-is_buildtime" :label="__('Build time')" :options="[
                                    ['value' => true, 'label' => __('Available during build (a change needs a rebuild)')],
                                    ['value' => false, 'label' => __('Not available during build')],
                                ]"
                                    :helper="__('Make this variable available during the Docker build process. Useful for build secrets and dependencies.<br><br>A change to a build-time variable needs a new build, because the variable can change the image. A restart cannot apply it. Select <b>Not available during build</b> when only the running application reads the variable. Then a restart applies a change.')"
                                    :disabled="! $canUpdate" />
                            @endif
                            @if ($showRuntime)
                                <x-forms.listbox id="is_runtime" htmlId="{{ $this->getId() }}-is_runtime" :label="__('Runtime')" :options="[
                                    ['value' => true, 'label' => __('Available in the container')],
                                    ['value' => false, 'label' => __('Not available in the container')],
                                ]" :helper="__('Make this variable available in the running container at runtime.')"
                                    :disabled="! $canUpdate" />
                            @endif
                        </div>
                    @endif

                    @if (!$isSharedVariable)
                        <x-environment-variable-warning :problematic-variables="$problematicVariables" />
                    @endif

                    @if ($canUpdate || auth()->user()?->can('delete', $this->env))
                        <div
                            class="flex flex-wrap items-center justify-between gap-2 border-t border-neutral-200 pt-4 dark:border-white/[0.07]">
                            <div data-environment-variable-delete-action>
                                @can('delete', $this->env)
                                    @if (!$isMagicVariable)
                                        <x-modal-confirmation :title="__('Confirm Environment Variable Deletion?')" isErrorButton
                                            :buttonTitle="__('Delete')" submitAction="delete"
                                            :actions="[__('The selected environment variable will be permanently deleted.')]"
                                            confirmationText="{{ $key }}"
                                            :confirmationLabel="__('Please confirm the execution of the actions by entering the Environment Variable Name below')"
                                            :shortConfirmationLabel="__('Environment Variable Name')" :confirmWithPassword="false"
                                            :step2ButtonText="__('Permanently Delete')" />
                                    @endif
                                @endcan
                            </div>
                            <div class="ml-auto flex flex-wrap gap-2" data-environment-variable-update-actions>
                                @if ($this->connectLink)
                                    <a href="{{ $this->connectLink }}" class="button" title="{{ __('Add this variable to resources, and see which resources use it') }}">
                                        <x-reicon name="link" class="size-3.5" />
                                        {{ __('Connect to resources') }}
                                    </a>
                                @endif
                                @if ($canUpdate && !$isLocked && !$isMagicVariable)
                                    <div wire:key="env-lock-action-{{ $env->id }}">
                                        <x-modal-confirmation :title="__('Lock Environment Variable?')" :buttonTitle="__('Lock')"
                                            submitAction="lock"
                                            :actions="['The value will be hidden. You cannot see or copy it again.', 'You can still replace the value with a new one, but you cannot unlock the variable.']"
                                            :confirmWithText="false" :confirmWithPassword="false" :step2ButtonText="__('Lock')" />
                                    </div>
                                @endif
                                @if ($canUpdate && !$isDisabled)
                                    <fieldset disabled wire:dirty.attr.remove="disabled">
                                        <x-forms.button type="submit" isHighlighted wire:target="submit">
                                            {{ __('Update variable') }}
                                        </x-forms.button>
                                    </fieldset>
                                @endif
                            </div>
                        </div>
                    @endif
                </form>
            </x-modal-input>
        </div>
    </div>
</div>
