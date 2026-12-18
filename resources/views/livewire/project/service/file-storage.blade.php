<div>
    <div class="flex flex-col gap-4">
        @if ($fileStorage->is_too_large)
            <x-callout type="warning" :title="__('File too large')">
                {{ __('File on server exceeds 5 MB and cannot be edited from the UI. Edit it directly on the server.') }}
            </x-callout>
        @elseif ($fileStorage->is_host_file)
            <x-callout type="info" :title="__('Host-managed file')">
                {{ __('This host file mount is bind-only. Coolify will not create, edit, load, chmod, or delete the source file.') }}
            </x-callout>
        @elseif ($isReadOnly)
            <x-callout type="info" :title="__('Read-only mount')">
                @if ($fileStorage->is_directory)
                    {{ __('This directory is mounted as read-only. You can convert it to a file, but you cannot delete it from the UI.') }}
                @else
                    {{ __('This file is mounted as read-only. You cannot edit or delete it from the UI.') }}
                @endif
            </x-callout>
        @endif
        <div class="flex flex-col justify-center text-sm select-text">
            <div class="grid gap-4 md:grid-cols-2">
                <x-forms.input :label="__('Source Path')" :value="$fileStorage->fs_path" readonly>
                    <x-slot:labelSuffix>
                        @if ($hasEnabledBackup)
                            <x-status-badge :as="$backupUrl ? 'a' : 'span'" :href="$backupUrl"
                                :status="__('Backup enabled')" type="success"
                                :class="$backupUrl ? 'cursor-pointer underline' : null" />
                        @endif
                    </x-slot:labelSuffix>
                </x-forms.input>
                <x-forms.input :label="__('Destination Path')" :value="$fileStorage->mount_path" readonly />
            </div>
        </div>
        @if (filled($fileStorage->variable_fs_path))
            <x-callout type="warning" title="Saved host path">
                This storage keeps its saved host path, so its data does not move. The variable in the Compose file
                gives <span class="font-mono">{{ $fileStorage->variable_fs_path }}</span>.
                @can('update', $resource)
                    <div class="pt-2">
                        <x-modal-confirmation title="Use the Variable Path?" buttonTitle="Use the variable path"
                            submitAction="useVariablePath" :confirmWithText="false" :confirmWithPassword="false"
                            warningMessage="The data stays at the saved host path. Coolify does not copy or delete it."
                            :actions="[
                                'From the next deployment, the storage mounts ' . $fileStorage->variable_fs_path . '.',
                                'Coolify does not move the data from ' . $fileStorage->fs_path . '. Copy it yourself if you need it.',
                            ]" step2ButtonText="Use the variable path" />
                    </div>
                @endcan
            </x-callout>
        @endif
        @if ($resource instanceof \App\Models\Application && $resource->git_based())
            @can('update', $resource)
                <div class="w-full sm:w-96">
                    <x-forms.listbox id="isPreviewSuffixEnabled" htmlId="{{ $this->getId() }}-isPreviewSuffixEnabled" :label="__('PR deployment suffix')"
                        :helper="__('Choose whether preview deployments receive an isolated -pr-N path suffix.')"
                        onChange="instantSave" :options="[
                            ['value' => true, 'label' => __('Add suffix')],
                            ['value' => false, 'label' => __('Share path')],
                        ]" />
                </div>
            @endcan
        @endif
        <form wire:submit='submit' class="flex flex-col gap-4">
            <x-unsaved-bar action="submit" />
            @can('update', $resource)
                <div class="flex flex-wrap items-center gap-2">
                    @if ($fileStorage->is_host_file)
                        @if (!$isReadOnly)
                            <x-modal-confirmation :ignoreWire="false" :title="__('Confirm Host File Mount Removal?')"
                                :buttonTitle="__('Delete')" isErrorButton submitAction="delete" :checkboxes="$deletionCheckboxes"
                                :actions="$deletionActions"
                                confirmationText="{{ $fs_path }}"
                                :confirmationLabel="__('Please confirm the execution of the actions by entering the Filepath below')"
                                :shortConfirmationLabel="__('Filepath')" />
                        @endif
                    @elseif ($fileStorage->is_directory)
                        <x-modal-confirmation :ignoreWire="false" :title="__('Confirm Directory Conversion to File?')"
                            :buttonTitle="__('Convert to file')" submitAction="convertToFile" :actions="[
                                __('All files in this directory will be permanently deleted and an empty file will be created in its place.'),
                            ]"
                            confirmationText="{{ $fs_path }}"
                            :confirmationLabel="__('Please confirm the execution of the actions by entering the Filepath below')"
                            :shortConfirmationLabel="__('Filepath')" :confirmWithPassword="false" :step2ButtonText="__('Convert to file')" />
                        @if ($resource instanceof \App\Models\Application && !$isReadOnly)
                            <x-modal-input :buttonTitle="__('Configure Backup')" :title="__('Configure Directory Backup')"
                                :wireIgnore="false">
                                <livewire:project.application.backup.create :application="$resource"
                                    :selected-target-key="'directory:' . $fileStorage->id"
                                    wire:key="configure-directory-backup-{{ $fileStorage->id }}" />
                            </x-modal-input>
                        @endif
                        @if (!$isReadOnly)
                            <x-modal-confirmation :ignoreWire="false" :title="__('Confirm Directory Deletion?')" :buttonTitle="__('Delete')"
                                isErrorButton submitAction="delete" :checkboxes="$deletionCheckboxes" :actions="$deletionActions"
                                confirmationText="{{ $fs_path }}"
                                :confirmationLabel="__('Please confirm the execution of the actions by entering the Filepath below')"
                                :shortConfirmationLabel="__('Filepath')" />
                        @endif
                    @else
                        @if (!$fileStorage->is_binary && !$fileStorage->is_too_large)
                            <x-modal-confirmation :ignoreWire="false" :title="__('Confirm File Conversion to Directory?')"
                                :buttonTitle="__('Convert to directory')" submitAction="convertToDirectory" :actions="[
                                    __('The selected file will be permanently deleted and an empty directory will be created in its place.'),
                                ]"
                                confirmationText="{{ $fs_path }}"
                                :confirmationLabel="__('Please confirm the execution of the actions by entering the Filepath below')"
                                :shortConfirmationLabel="__('Filepath')" :confirmWithPassword="false"
                                :step2ButtonText="__('Convert to directory')" />
                        @endif
                        <x-forms.button type="button" wire:click="loadStorageOnServer">{{ __('Load from server') }}</x-forms.button>
                        @if (!$isReadOnly)
                            <x-modal-confirmation :ignoreWire="false" :title="__('Confirm File Deletion?')" :buttonTitle="__('Delete')"
                                isErrorButton submitAction="delete" :checkboxes="$deletionCheckboxes" :actions="$deletionActions"
                                confirmationText="{{ $fs_path }}"
                                :confirmationLabel="__('Please confirm the execution of the actions by entering the Filepath below')"
                                :shortConfirmationLabel="__('Filepath')" />
                        @endif
                    @endif
                </div>
            @endcan
            @if (!$isReadOnly)
                @if (!$fileStorage->is_directory && !$fileStorage->is_host_file)
                    @can('update', $resource)
                        @if (data_get($resource, 'settings.is_preserve_repository_enabled'))
                            <div class="w-full sm:w-96">
                                <x-forms.checkbox instantSave :label="__('Is this based on the Git repository?')"
                                    id="isBasedOnGit"></x-forms.checkbox>
                            </div>
                        @endif
                        <x-forms.textarea
                            :label="$fileStorage->is_based_on_git ? __('Content (refreshed after a successful deployment)') : __('Content')"
                            :helper="__('The content shown may be outdated. Click \'Load from server\' to fetch the latest version.')"
                            rows="20" id="content" :useMonacoEditor="$isYamlFile" monacoEditorLanguage="yaml"
                            readonly="{{ $fileStorage->is_based_on_git || $fileStorage->is_binary || $fileStorage->is_too_large }}"></x-forms.textarea>
                    @else
                        @if (data_get($resource, 'settings.is_preserve_repository_enabled'))
                            <div class="w-full sm:w-96">
                                <x-forms.checkbox disabled :label="__('Is this based on the Git repository?')"
                                    id="isBasedOnGit"></x-forms.checkbox>
                            </div>
                        @endif
                        <x-callout type="info" :title="__('Hidden (only admins can view)')">
                            {{ __('The file content can contain secrets.') }}
                        </x-callout>
                    @endcan
                @endif
            @else
                {{-- Read-only view --}}
                @if (!$fileStorage->is_directory && !$fileStorage->is_host_file)
                    @if (data_get($resource, 'settings.is_preserve_repository_enabled'))
                        <div class="w-full sm:w-96">
                            <x-forms.checkbox disabled :label="__('Is this based on the Git repository?')"
                                id="isBasedOnGit"></x-forms.checkbox>
                        </div>
                    @endif
                    @can('update', $resource)
                        <x-forms.textarea
                            :label="$fileStorage->is_based_on_git ? __('Content (refreshed after a successful deployment)') : __('Content')"
                            :helper="__('The content shown may be outdated. Click \'Load from server\' to fetch the latest version.')"
                            rows="20" id="content" :useMonacoEditor="$isYamlFile" monacoEditorLanguage="yaml" disabled></x-forms.textarea>
                    @else
                        <x-callout type="info" :title="__('Hidden (only admins can view)')">
                            {{ __('The file content can contain secrets.') }}
                        </x-callout>
                    @endcan
                @endif
            @endif
        </form>
        @if ($isReadOnly && $fileStorage->is_directory && $resource instanceof \App\Models\Application)
            @can('update', $resource)
                <div>
                    <x-modal-input :buttonTitle="__('Configure Backup')" :title="__('Configure Directory Backup')" :wireIgnore="false">
                        <livewire:project.application.backup.create :application="$resource"
                            :selected-target-key="'directory:' . $fileStorage->id"
                            wire:key="configure-readonly-directory-backup-{{ $fileStorage->id }}" />
                    </x-modal-input>
                </div>
            @endcan
        @endif
    </div>
</div>
