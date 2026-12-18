<div class="application-settings-form flex flex-col gap-6">
    <form wire:submit="submit" class="flex flex-col gap-6">
        <x-unsaved-bar action="submit" />

        <x-application.settings-section id="database-details-section" :title="__('Database details')"
            :description="__('Manage the identity, container image, and credentials of this PostgreSQL database.')">
            <x-slot:actions>
                <x-modal-input :title="__('Resource details')" :buttonTitle="__('Details')">
                    <livewire:project.shared.resource-details :resource="$database" />
                </x-modal-input>
            </x-slot:actions>
            <div class="grid gap-4 lg:grid-cols-2">
                <x-forms.input :label="__('Name')" id="name" canGate="update" :canResource="$database" />
                <x-forms.input :label="__('Description')" id="description" canGate="update" :canResource="$database" />
                <div class="lg:col-span-2">
                    <x-forms.input :label="__('Image')" id="image" required canGate="update" :canResource="$database"
                        :helper="__('Use a published :image image from Docker Hub.', ['image' => 'PostgreSQL'])" />
                </div>
            </div>
            <x-application.settings-subsection id="credentials-section" :title="__('Credentials')" :helper="__('Keep these values aligned with the credentials configured inside PostgreSQL.')">
                @if ($database->started_at)
                    <x-callout type="warning" :title="__('Keep credentials synchronized')">
                        {{ __('Changing values here does not update PostgreSQL. Update PostgreSQL first, then synchronize the values here so backups and other automations continue working.') }}
                    </x-callout>
                @endif
                <div class="{{ $database->started_at ? 'mt-4 ' : '' }}grid gap-4 lg:grid-cols-2">
                    <x-forms.input :label="__('Username')" id="postgresUser" :placeholder="__('If empty: postgres')"
                        canGate="update" :canResource="$database" />
                    @if ($isPasswordHiddenForMember)
                        <x-forms.input :label="__('Password')" disabled :value="__('Hidden (only admins can view)')" />
                    @else
                        <x-forms.input :label="__('Password')" id="postgresPassword" type="password" required
                            canGate="update" :canResource="$database" />
                    @endif
                    <x-forms.input :label="__('Initial database')" id="postgresDb"
                        :placeholder="__('If empty, it will match the username.')"
                        :readonly="(bool) $database->started_at" canGate="update" :canResource="$database"
                        helper="{{ $database->started_at ? __('You can only change this in the database.') : null }}" />
                </div>
            </x-application.settings-subsection>
            <x-application.settings-subsection id="initialization-section" :title="__('Initialization')" :helper="__('Configure the options used when PostgreSQL creates its initial data directory.')">
                <div class="grid gap-4 lg:grid-cols-2">
                    <x-forms.input :label="__('Initial database arguments')" id="postgresInitdbArgs"
                        placeholder="{{ __('Leave empty to use the image default.') }}" canGate="update" :canResource="$database"
                        :helper="__('Used only on the first start, when PostgreSQL creates the data directory. To apply a change later, delete the data volume or edit the files in the database.')" />
                    <x-forms.input :label="__('Host authentication method')" id="postgresHostAuthMethod"
                        placeholder="{{ __('Leave empty to use the image default.') }}" canGate="update" :canResource="$database"
                        :helper="__('Used only on the first start, when PostgreSQL creates the data directory. To apply a change later, delete the data volume or edit the files in the database.')" />
                </div>
            </x-application.settings-subsection>
        </x-application.settings-section>

        <x-application.settings-section id="access-section" :title="__('Access')"
            :description="__('How applications and clients connect to this database, and whether it is reachable from the internet.')">
            <x-slot:actions>
                @if ($isPublic)
                    <x-process-dialog closeWithX size="xl">
                        <x-slot:title>{{ __('Proxy logs') }}</x-slot:title>
                        <x-slot:content>
                            <livewire:project.shared.get-logs :server="$server" :resource="$database"
                                container="{{ data_get($database, 'uuid') }}-proxy" :collapsible="false" lazy />
                        </x-slot:content>
                        <x-forms.button @click="processDialogOpen = true">{{ __('View logs') }}</x-forms.button>
                    </x-process-dialog>
                @endif
            </x-slot:actions>
            <x-application.settings-subsection id="connection-section" :title="__('Connection')" :helper="__('Use these URLs to connect to the database.')" first>
                <livewire:project.database.postgresql.status-info :database="$database" />
            </x-application.settings-subsection>
            <x-application.settings-subsection id="public-access-section" :title="__('Public access')" :helper="__('Expose this database through the managed TCP proxy.')" class="relative">
                <x-table.loading target="instantSave" :text="__('Updating public access...')" />
                <div class="grid gap-4 lg:grid-cols-2">
                    <div wire:key="public-access-{{ $publicPort ?: 'unset' }}">
                        <x-forms.listbox id="isPublic" :label="__('Access')" live onChange="instantSave" :onChangeArgs="[]"
                            :disabled="! auth()->user()->can('update', $database)" canGate="update" :canResource="$database" :options="[
                                ['value' => false, 'label' => __('Private')],
                                ['value' => true, 'label' => blank($publicPort) ? __('Public through TCP proxy (set public port first)') : __('Public through TCP proxy'), 'disabled' => blank($publicPort)],
                            ]" />
                    </div>
                    <x-forms.input type="number" placeholder="5432" disabled="{{ $isPublic }}" id="publicPort"
                        :label="__('Public port')" canGate="update" :canResource="$database" />
                    <x-forms.input type="number" placeholder="3600" disabled="{{ $isPublic }}" id="publicPortTimeout"
                        :label="__('Proxy timeout')" :helper="__('Timeout in seconds. The default is 3600.')"
                        canGate="update" :canResource="$database" />
                    <x-forms.input placeholder="3000:5432" id="portsMappings" :label="__('Port mappings')"
                        :helper="__('Comma-separated host-to-container mappings, for example 3000:5432.')"
                        canGate="update" :canResource="$database" />
                </div>
            </x-application.settings-subsection>
        </x-application.settings-section>

        <x-application.settings-section id="container-section" :title="__('Container')"
            :description="__('Docker options, configuration, and log forwarding for the database container.')">
            @if ($isPasswordHiddenForMember)
                <x-forms.input :label="__('Custom Docker options')" disabled value="Hidden (only admins can view)" />
            @else
                <x-forms.input
                    :helper="__('Add supported docker run options used when the container starts. Unsupported options can interfere with Coolify automation.')"
                    placeholder="--cap-add SYS_ADMIN --device=/dev/fuse"
                    id="customDockerRunOptions" :label="__('Custom Docker options')" canGate="update"
                    :canResource="$database" />
            @endif
            <x-application.settings-subsection id="configuration-section" :title="__('Configuration')" :helper="__('Override the PostgreSQL configuration used by this container.')">
                @if ($isPasswordHiddenForMember)
                    <x-forms.input :label="__('Custom PostgreSQL configuration')" disabled value="Hidden (only admins can view)" />
                @else
                    <x-forms.textarea :label="__('Custom PostgreSQL configuration')" rows="10" id="postgresConf"
                        canGate="update" :canResource="$database" />
                @endif
            </x-application.settings-subsection>
            <x-application.settings-subsection id="log-delivery-section" :title="__('Log delivery')" :helper="__('Forward container logs to the drain configured on the server.')">
                <x-forms.listbox canGate="update" :canResource="$database" id="isLogDrainEnabled" :label="__('Log drain')" live onChange="instantSaveAdvanced"
                    :disabled="! auth()->user()->can('update', $database)" :options="[
                        ['value' => false, 'label' => __('Do not forward logs')],
                        ['value' => true, 'label' => __('Forward logs to the server drain')],
                    ]" />
            </x-application.settings-subsection>
        </x-application.settings-section>
    </form>

    <x-application.settings-section id="initialization-scripts-section" :title="__('Initialization scripts')"
        :description="__('Run SQL files in order when :engine initializes for the first time.', ['engine' => 'PostgreSQL'])" flush>
        <x-slot:actions>
            @can('update', $database)
                <x-modal-input :buttonTitle="__('+ Add')" :title="__('New initialization script')">
                    <form class="flex w-full flex-col gap-4" wire:submit="save_new_init_script">
                        <x-forms.input placeholder="create_test_db.sql" id="new_filename" :label="__('Filename')" required />
                        <x-forms.textarea rows="16" placeholder="CREATE DATABASE test;" id="new_content"
                            :label="__('Content')" required />
                        <div class="flex justify-end border-t border-neutral-200 pt-4 dark:border-white/[0.08]">
                            <x-forms.button type="submit">{{ __('Add script') }}</x-forms.button>
                        </div>
                    </form>
                </x-modal-input>
            @endcan
        </x-slot:actions>
        <div class="divide-y divide-neutral-200 dark:divide-border-subtle">
            @if ($isPasswordHiddenForMember)
                <x-empty :title="__('Hidden (only admins can view)')"
                    :description="__('Initialization scripts can contain credentials.')" />
            @else
                @forelse($initScripts ?? [] as $script)
                    <livewire:project.database.init-script :database="$database" :script="$script"
                        :wire:key="'init-script-'.md5($script['filename'])" />
                @empty
                    <x-empty :title="__('No initialization scripts')"
                        :description="__('Add a SQL file to run during the first PostgreSQL initialization.')" />
                @endforelse
            @endif
        </div>
    </x-application.settings-section>
</div>
