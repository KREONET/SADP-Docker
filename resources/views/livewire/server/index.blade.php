<div class="application-settings-form w-full">
    <x-slot:title>
        {{ __('Servers') }} | {{ brand_name() }}
    </x-slot>

    <div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <h1 class="min-w-0 text-[24px]! leading-7! font-semibold! tracking-tight!">{{ __('Servers') }}</h1>
        <div class="flex flex-wrap items-center gap-2">
            @if (\App\Livewire\Server\Index::sentinelInstallableServers()->isNotEmpty())
                <x-forms.button type="button" wire:click="installSentinelOnAllServers"
                    :title="__('Install Sentinel on every validated server where it is missing or outdated')">
                    <x-reicon name="refresh" class="size-3.5" />
                    {{ __('Install Sentinel on all servers') }}
                </x-forms.button>
            @endif
            @can('create', App\Models\Server::class)
                <a href="{{ route('server.create') }}" {{ wireNavigate() }}
                    class="button w-fit shrink-0 whitespace-nowrap button-highlighted">
                    <x-reicon name="plus" class="size-3.5" />
                    {{ __('New server') }}
                </a>
            @endcan
        </div>
    </div>

    @php
        $resourceCounts = \App\Models\Server::definedResourceCounts($servers);
        $serverRows = $servers->map(function ($server) use ($resourceCounts) {
            $isTransferredAway = $server->isTransferredAway();
            $isReady = $server->settings->is_reachable
                && $server->settings->is_usable
                && ! $server->settings->force_disabled
                && ! $isTransferredAway;
            $proxyNeedsAttention = $isReady && $server->proxySet()
                && ($server->proxy->status !== 'running' || $server->hasCurrentTraefikOutdatedInfo());
            $sentinelNeedsAttention = $isReady && $server->isSentinelEnabled() && $server->sentinelStatus() === 'out_of_sync';

            $status = match (true) {
                $isTransferredAway => __('Transferred away'),
                $server->settings->force_disabled => __('Disabled'),
                $proxyNeedsAttention || $sentinelNeedsAttention => __('Attention required'),
                $isReady => __('Ready'),
                default => __('Validation required'),
            };

            $statusType = match (true) {
                $proxyNeedsAttention || $sentinelNeedsAttention => 'warning',
                $isReady => 'success',
                $isTransferredAway || $server->settings->force_disabled => 'error',
                default => 'error',
            };

            $patchStatus = auth()->user()?->can('viewSecurity', $server) ? $server->settings->patchStatus() : null;
            $patchBadges = [];
            if ($patchStatus !== null) {
                $patchBadges[] = match (true) {
                    $patchStatus['error'] !== null => ['label' => 'Patch check failed', 'type' => 'error'],
                    $patchStatus['security'] > 0 => ['label' => $patchStatus['security'].' security '.str('update')->plural($patchStatus['security']), 'type' => 'error'],
                    $patchStatus['updates'] > 0 => ['label' => $patchStatus['updates'].' '.str('update')->plural($patchStatus['updates']), 'type' => 'warning'],
                    default => ['label' => 'Up to date', 'type' => 'success'],
                };
                if ($patchStatus['error'] === null && $patchStatus['reboot_required']) {
                    $patchBadges[] = ['label' => 'Reboot required', 'type' => 'warning'];
                }
            }

            $network = $server->networkZone();

            return [
                'uuid' => $server->uuid,
                'name' => $server->name,
                'network' => $network,
                'networkLabel' => $network === 'internal' ? __('Internal network') : __('External network'),
                'description' => $server->description,
                'href' => route('server.show', ['server_uuid' => $server->uuid]),
                'patchesHref' => route('server.security.patches', ['server_uuid' => $server->uuid]),
                'status' => $status,
                'statusType' => $statusType,
                'resourceCount' => $resourceCounts[$server->id] ?? 0,
                'patchStatus' => $patchStatus === null ? null : [
                    'failed' => $patchStatus['error'] !== null,
                    'updates' => $patchStatus['error'] === null ? $patchStatus['updates'] : 0,
                    'security' => $patchStatus['error'] === null ? $patchStatus['security'] : 0,
                    'rebootRequired' => $patchStatus['error'] === null && $patchStatus['reboot_required'],
                ],
                'patchBadges' => $patchBadges,
                'patchCheckedAt' => $patchStatus === null ? null : 'Patches checked '.$patchStatus['checked_at']->diffForHumans(),
            ];
        })->values();

        $patchStatuses = $serverRows->pluck('patchStatus')->filter();
        $showPatches = $patchStatuses->isNotEmpty();
    @endphp

    <div x-data="{
        search: '',
        network: 'all',
        viewMode: @js($this->listView('servers', 'table')),
        servers: @js($serverRows),
        get filteredServers() {
            const query = this.search.trim().toLowerCase();
            const servers = this.network === 'all' ? this.servers : this.servers.filter(server => server.network === this.network);
            if (!query) return servers;
            return servers.filter(server =>
                [server.name, server.description, server.status, server.networkLabel, ...server.patchBadges.map(badge => badge.label)]
                    .some(value => String(value || '').toLowerCase().includes(query))
            );
        },
        networkCount(network) {
            return network === 'all' ? this.servers.length : this.servers.filter(server => server.network === network).length;
        },
        openPatches(url) {
            window.Livewire.navigate(url);
        },
        setViewMode(mode) {
            this.viewMode = mode;
            this.$wire.saveListView('servers', mode);
        }
    }">
        @if ($servers->isEmpty() && $sharedServers->isEmpty())
            <x-empty :title="__('No servers yet')"
                :description="__('Add a server to deploy applications, databases, and services.')"
                icon-name="servers" />
        @elseif ($servers->isNotEmpty())
            <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="relative w-full sm:max-w-sm">
                    <x-reicon name="search"
                        class="pointer-events-none absolute top-1/2 left-2.5 z-10 size-3.5 -translate-y-1/2 text-neutral-400 dark:text-fg-faint" />
                    <input x-model.debounce.150ms="search" type="search" placeholder="{{ __('Search servers') }}"
                        class="h-8! w-full rounded-lg! border-neutral-200! bg-white! py-0! pr-8! pl-8! text-[12px]! shadow-none! placeholder:text-neutral-400 focus:border-accent! focus:ring-0! dark:border-white/[0.08]! dark:bg-white/[0.035]! dark:text-fg! dark:placeholder:text-fg-faint">
                    <button x-cloak x-show="search" x-on:click="search = ''" type="button"
                        class="absolute top-1/2 right-2 flex size-5 -translate-y-1/2 items-center justify-center rounded text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-black dark:text-fg-faint dark:hover:bg-white/[0.07] dark:hover:text-fg"
                        aria-label="{{ __('Clear search') }}">
                        <x-reicon name="x" class="size-3" />
                    </button>
                </div>

                <div class="flex flex-wrap items-center gap-3 sm:justify-end">
                    <div role="group" aria-label="{{ __('Network') }}" data-network-filter
                        class="inline-flex h-8 items-center rounded-lg border border-neutral-200 bg-white p-0.5 text-[12px] dark:border-white/[0.08] dark:bg-white/[0.035]">
                        @foreach (['all' => __('All'), 'internal' => __('Internal network'), 'external' => __('External network')] as $networkValue => $networkName)
                            <button type="button" x-on:click="network = @js($networkValue)"
                                :aria-pressed="network === @js($networkValue)"
                                :class="network === @js($networkValue) ? 'bg-neutral-100 text-black dark:bg-white/[0.09] dark:text-fg' : 'text-neutral-500 hover:text-black dark:text-fg-faint dark:hover:text-fg'"
                                class="flex h-full items-center gap-1.5 rounded-md px-2.5 font-medium transition-colors">
                                {{ $networkName }}
                                <span class="text-[11px] text-neutral-400 dark:text-fg-faint" x-text="networkCount(@js($networkValue))"></span>
                            </button>
                        @endforeach
                    </div>
                    <x-canvas-view-toggle :list-url="route('server.index')"
                        :canvas-url="route('server.canvas.index')" />
                </div>
            </div>

            <div x-cloak x-show="viewMode === 'grid'"
                class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($servers as $server)
                    @php
                        $serverRow = $serverRows->firstWhere('uuid', $server->uuid);
                    @endphp
                    <a x-cloak
                        x-show="filteredServers.some(server => server.uuid === @js($server->uuid))"
                        href="{{ $serverRow['href'] }}" {{ wireNavigate() }}
                        class="group relative flex min-h-28 flex-col rounded-xl border border-neutral-200 bg-white p-3 shadow-sm transition-all hover:-translate-y-px hover:border-neutral-300 hover:no-underline hover:shadow-md dark:border-white/[0.08] dark:bg-white/[0.05] dark:hover:border-white/[0.14]">
                        @if ($server->isMetricsEnabled())
                            <livewire:dashboard.server-metrics-chart :server="$server"
                                :key="'server-index-metrics-'.$server->uuid" />
                        @endif

                        <div class="relative z-10 flex items-start gap-3">
                            <div
                                class="resource-glyph flex size-8 shrink-0 items-center justify-center rounded-lg border border-neutral-200 bg-neutral-50 text-neutral-500">
                                <x-reicon name="servers" class="size-4" />
                            </div>
                            <div class="min-w-0 flex-1 self-center">
                                <h2 class="truncate text-[13px]! leading-4! font-semibold! text-black dark:text-fg">
                                    {{ $serverRow['name'] }}
                                </h2>
                                @if (filled($serverRow['description']))
                                    <p class="mt-0.5 truncate text-[11px] text-neutral-500 dark:text-fg-faint">
                                        {{ $serverRow['description'] }}
                                    </p>
                                @endif
                                <span data-network-badge="{{ $serverRow['network'] }}" @class([
                                    'mt-1 inline-flex rounded px-1.5 py-px text-[10px] font-medium',
                                    'bg-sky-500/10 text-sky-700 dark:text-sky-300' => $serverRow['network'] === 'internal',
                                    'bg-violet-500/10 text-violet-700 dark:text-violet-300' => $serverRow['network'] === 'external',
                                ])>{{ $serverRow['networkLabel'] }}</span>
                            </div>
                            @if ($serverRow['statusType'] !== 'success')
                                <span data-tooltip="{{ $serverRow['status'] }}"
                                    aria-label="{{ __('Server status: :status', ['status' => $serverRow['status']]) }}"
                                    @class([
                                        'ml-auto flex size-6 shrink-0 items-center justify-center rounded-md',
                                        'text-orange-500 dark:text-warning' => $serverRow['statusType'] === 'warning',
                                        'text-red-500 dark:text-red-400' => $serverRow['statusType'] === 'error',
                                    ])>
                                    <x-reicon name="alert-triangle" class="size-4" />
                                </span>
                            @endif
                        </div>

                        @php
                            $cardPatchBadges = array_filter($serverRow['patchBadges'], fn ($badge) => $badge['type'] !== 'success');
                        @endphp
                        @if ($cardPatchBadges !== [])
                            <div class="relative z-10 mt-auto flex cursor-pointer flex-wrap gap-1.5 pt-3"
                                role="link" tabindex="0" aria-label="{{ __('Open patches') }}"
                                @click.prevent.stop="openPatches(@js($serverRow['patchesHref']))"
                                @keydown.enter.prevent.stop="openPatches(@js($serverRow['patchesHref']))"
                                data-tooltip="{{ $serverRow['patchCheckedAt'] }}">
                                @foreach ($cardPatchBadges as $badge)
                                    <x-status-badge :status="$badge['label']" :type="$badge['type']" />
                                @endforeach
                            </div>
                        @endif
                    </a>
                @endforeach
            </div>

            <div x-show="viewMode === 'table'"
                class="overflow-x-auto rounded-xl border border-neutral-200 bg-white shadow-sm dark:border-white/[0.08] dark:bg-white/[0.05]">
                <div @class([
                    'grid min-w-[480px] grid-cols-[minmax(0,1fr)_9.5rem] border-b border-neutral-200 bg-neutral-50 px-4 py-2.5 text-[11px] font-medium text-neutral-500 md:min-w-[560px] md:grid-cols-[minmax(0,1fr)_6rem_9.5rem] dark:border-white/[0.08] dark:bg-white/[0.05] dark:text-fg-faint',
                    'lg:min-w-[760px] lg:grid-cols-[minmax(0,1fr)_6rem_12rem_9.5rem]' => $showPatches,
                ])>
                    <div>{{ __('Server') }}</div>
                    <div class="hidden md:block">{{ __('Resources') }}</div>
                    @if ($showPatches)
                        <div class="hidden lg:block">{{ __('Patches') }}</div>
                    @endif
                    <div>{{ __('Status') }}</div>
                </div>
                <template x-for="server in filteredServers" :key="server.uuid">
                    <a :href="server.href" {{ wireNavigate() }}
                        @class([
                            'grid min-h-14 min-w-[480px] grid-cols-[minmax(0,1fr)_9.5rem] items-center border-b border-neutral-200 px-4 py-2.5 text-[12px] transition-colors last:border-b-0 hover:bg-neutral-50 hover:no-underline md:min-w-[560px] md:grid-cols-[minmax(0,1fr)_6rem_9.5rem] dark:border-white/[0.07] dark:hover:bg-white/[0.025]',
                            'lg:min-w-[760px] lg:grid-cols-[minmax(0,1fr)_6rem_12rem_9.5rem]' => $showPatches,
                        ])>
                        <div class="flex min-w-0 items-center gap-3">
                            <div
                                class="resource-glyph flex size-8 shrink-0 items-center justify-center rounded-lg border border-neutral-200 bg-neutral-50 text-neutral-500">
                                <x-reicon name="servers" class="size-4" />
                            </div>
                            <div class="min-w-0">
                                <p class="flex min-w-0 items-center gap-1.5">
                                    <span class="truncate text-[13px] font-semibold text-black dark:text-fg"
                                        x-text="server.name"></span>
                                    <span class="inline-flex shrink-0 rounded px-1.5 py-px text-[10px] font-medium"
                                        :class="server.network === 'internal' ? 'bg-sky-500/10 text-sky-700 dark:text-sky-300' : 'bg-violet-500/10 text-violet-700 dark:text-violet-300'"
                                        x-text="server.networkLabel"></span>
                                </p>
                                <p class="truncate text-[11px] text-neutral-500 dark:text-fg-faint"
                                    x-text="server.description"></p>
                            </div>
                            <span x-show="server.statusType !== 'success'" :data-tooltip="server.status"
                                :aria-label="@js(__('Server status:')) + ' ' + server.status"
                                class="ml-auto flex size-6 shrink-0 items-center justify-center rounded-md md:hidden"
                                :class="server.statusType === 'warning' ? 'text-orange-500 dark:text-warning' : 'text-red-500 dark:text-red-400'">
                                <x-reicon name="alert-triangle" class="size-4" />
                            </span>
                        </div>
                        <div class="hidden text-[12px] font-medium text-neutral-600 md:block dark:text-fg-dim">
                            <span class="inline-flex items-center gap-1" :title="(server.resourceCount === 1 ? @js(__(':count resource')) : @js(__(':count resources'))).replace(':count', server.resourceCount)">
                                <x-reicon name="grid" class="size-3.5 text-neutral-400 dark:text-fg-faint" />
                                <span x-text="server.resourceCount"></span>
                            </span>
                        </div>
                        @if ($showPatches)
                            <div class="hidden cursor-pointer flex-wrap gap-1 lg:flex" :data-tooltip="server.patchCheckedAt"
                                role="link" tabindex="0" aria-label="{{ __('Open patches') }}"
                                @click.prevent.stop="openPatches(server.patchesHref)"
                                @keydown.enter.prevent.stop="openPatches(server.patchesHref)">
                                <template x-for="badge in server.patchBadges" :key="badge.label">
                                    <x-status-badge :dynamic="true">
                                        <span class="relative inline-flex size-1.5 shrink-0 rounded-full"
                                            :class="{
                                                'bg-emerald-500': badge.type === 'success',
                                                'bg-warning': badge.type === 'warning',
                                                'bg-red-500': badge.type === 'error',
                                            }"></span>
                                        <span class="truncate" x-text="badge.label"></span>
                                    </x-status-badge>
                                </template>
                            </div>
                        @endif
                        <div class="flex items-center gap-1.5 text-[13px] text-neutral-700 dark:text-fg">
                            <span class="hidden size-1.5 shrink-0 rounded-full md:inline-block"
                                :class="{ 'bg-emerald-500': server.statusType === 'success', 'bg-warning': server.statusType === 'warning', 'bg-red-500': server.statusType !== 'success' && server.statusType !== 'warning' }"></span>
                            <span x-text="server.status"></span>
                        </div>
                    </a>
                </template>
            </div>

            <div x-show="filteredServers.length === 0"
                class="flex min-h-52 flex-col items-center justify-center rounded-xl border border-neutral-200 bg-white px-6 text-center dark:border-white/[0.08] dark:bg-white/[0.05]">
                <x-reicon name="search" class="mb-3 size-6 text-neutral-300 dark:text-fg-faint" />
                <p class="text-[13px] font-medium">{{ __('No matching servers') }}</p>
                <p class="mt-1 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('Try a different search.') }}</p>
            </div>
        @endif

        @if ($sharedServers->isNotEmpty())
            <section @class(['mt-8' => $servers->isNotEmpty()])>
                <h2 class="text-[15px]! leading-5! font-semibold!">{{ __('Shared servers') }}</h2>
                <p class="mt-1 mb-3 text-[12px] text-neutral-500 dark:text-fg-dim">
                    {{ __('A platform administrator shared these servers with every team. Choose one when you create a new resource. Only the administrator can manage them.') }}
                </p>
                <div
                    class="overflow-x-auto rounded-xl border border-neutral-200 bg-white shadow-sm dark:border-white/[0.08] dark:bg-white/[0.05]">
                    @foreach ($sharedServers as $sharedServer)
                        @php
                            $isSharedServerReady = $sharedServer->settings->is_reachable
                                && $sharedServer->settings->is_usable
                                && ! $sharedServer->settings->force_disabled;
                        @endphp
                        <div
                            class="flex min-h-14 items-center gap-3 border-b border-neutral-200 px-4 py-2.5 text-[12px] last:border-b-0 dark:border-white/[0.07]">
                            <div
                                class="flex size-8 shrink-0 items-center justify-center rounded-lg border border-neutral-200 bg-neutral-50 text-neutral-500 dark:border-white/[0.1] dark:bg-white/[0.035] dark:text-fg-dim">
                                <x-reicon name="servers" class="size-4" />
                            </div>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-[13px] font-semibold text-black dark:text-fg">
                                    {{ $sharedServer->name }}
                                </p>
                                <p class="truncate text-[11px] text-neutral-500 dark:text-fg-faint">
                                    {{ $sharedServer->description }}
                                </p>
                            </div>
                            <x-status-badge :label="__('Shared')" />
                            <span class="flex items-center gap-2 text-[11px] font-medium text-neutral-600 dark:text-fg-dim">
                                <span @class([
                                    'size-2 shrink-0 rounded-full',
                                    'bg-green-500 dark:bg-green-400' => $isSharedServerReady,
                                    'bg-red-500 dark:bg-red-400' => ! $isSharedServerReady,
                                ])></span>
                                {{ $isSharedServerReady ? __('Ready') : __('Not ready') }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        @isset($error)
            <div class="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-[12px] text-red-700 dark:border-red-500/20 dark:bg-red-500/[0.06] dark:text-red-300">
                {{ $error }}
            </div>
        @endisset
    </div>
</div>
