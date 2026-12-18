@php
    $resolveStatus = function (mixed $value, bool $visible, bool $hasError): string {
        if (! $visible) {
            return 'pending';
        }

        if ($value === true) {
            return 'success';
        }

        if ($hasError) {
            return 'error';
        }

        return 'running';
    };

    $showUptime = true;
    $showOs = (bool) $uptime;
    $showPrerequisites = (bool) ($uptime && $supported_os_type);
    $showDocker = (bool) ($uptime && $supported_os_type && $prerequisites_installed);
    $showCompose = $showDocker;
    $showVersion = (bool) ($showDocker && $docker_compose_installed);
    $dockerValidated = (bool) ($uptime
        && $supported_os_type
        && $prerequisites_installed
        && $docker_installed
        && $docker_compose_installed
        && $docker_version);
    $showSentinel = $dockerValidated && $sentinel_installed !== null;
    $sentinelInstalling = $showSentinel && $sentinel_installed === false && blank($sentinel_error);
    $validationComplete = $dockerValidated && ($sentinel_installed === null || $sentinel_installed === true);

    $checkpoints = [
        [
            'title' => __('Server is reachable'),
            'description' => __('Verify SSH connectivity and key-based authentication'),
            'status' => $resolveStatus($uptime === null ? null : (bool) $uptime, $showUptime, (bool) $error && ! $uptime),
            'visible' => $showUptime,
        ],
        [
            'title' => __('Supported OS type'),
            'description' => __('Confirm a supported Linux distribution'),
            'status' => $resolveStatus($supported_os_type === null ? null : (bool) $supported_os_type, $showOs, (bool) $error && $showOs && ! $supported_os_type),
            'visible' => $showOs,
        ],
        [
            'title' => __('Prerequisites are installed'),
            'description' => __('Install required system packages when missing'),
            'status' => $resolveStatus($prerequisites_installed === null ? null : (bool) $prerequisites_installed, $showPrerequisites, (bool) $error && $showPrerequisites && ! $prerequisites_installed),
            'visible' => $showPrerequisites,
        ],
        [
            'title' => __('Docker is installed'),
            'description' => __('Install or detect Docker Engine'),
            'status' => $resolveStatus($docker_installed === null ? null : (bool) $docker_installed, $showDocker, (bool) $error && $showDocker && ! $docker_installed),
            'visible' => $showDocker,
        ],
        [
            'title' => __('Docker Compose is installed'),
            'description' => __('Install or detect Docker Compose'),
            'status' => $resolveStatus($docker_compose_installed === null ? null : (bool) $docker_compose_installed, $showCompose, (bool) $error && $showCompose && ! $docker_compose_installed),
            'visible' => $showCompose,
        ],
        [
            'title' => __('Minimum Docker version'),
            'description' => __('Require Docker Engine :version or newer', ['version' => str(config('constants.docker.minimum_required_version'))->before('.')]),
            'status' => $resolveStatus(
                isset($docker_version) ? (bool) $docker_version : null,
                $showVersion,
                (bool) $error && $showVersion && isset($docker_version) && ! $docker_version
            ),
            'visible' => $showVersion,
        ],
    ];

    if ($showSentinel) {
        $checkpoints[] = [
            'title' => __('Sentinel is installed'),
            'description' => __('Install the Sentinel monitoring agent on the server'),
            'status' => $resolveStatus($sentinel_installed, true, filled($sentinel_error)),
            'visible' => true,
        ];
    }
@endphp

<div class="flex h-full min-h-0 flex-col gap-4 overflow-y-auto scrollbar">
    @if ($ask)
        <div
            class="rounded-[10px] border border-neutral-200 bg-neutral-50 px-4 py-3 text-[13px] leading-5 text-neutral-600 dark:border-white/[0.08] dark:bg-white/[0.05] dark:text-fg-dim">
            {{ __('This will revalidate the server, install or update Docker Engine, Docker Compose, and related configuration. Docker Engine will restart, so running containers may be briefly unreachable.') }}
        </div>
        <x-forms.button isHighlighted wire:click="startValidatingAfterAsking">
            {{ __('Continue') }}
        </x-forms.button>
    @else
        <div data-validation-checkpoints
            @if ($sentinelInstalling) wire:poll.5s="checkSentinelInstallation" @endif
            class="shrink-0 overflow-hidden rounded-[10px] border border-neutral-200 dark:border-white/[0.08]">
            <div class="border-b border-neutral-200 px-4 py-2.5 dark:border-white/[0.08]">
                <h3 class="text-[13px] font-medium text-neutral-600 dark:text-fg-dim">{{ __('Validation checkpoints') }}</h3>
            </div>
            <div class="divide-y divide-neutral-200 dark:divide-white/[0.07]" role="list" aria-label="Validation checkpoints">
                @foreach ($checkpoints as $checkpoint)
                    <x-checkpoint-item role="listitem" :title="$checkpoint['title']" :description="$checkpoint['description']"
                        :status="$checkpoint['status']" />
                @endforeach
            </div>
        </div>

        @if ($validationComplete)
            <div class="mt-auto flex shrink-0 items-center justify-between gap-3 rounded-[10px] border border-emerald-500/20 bg-emerald-500/[0.06] px-4 py-3">
                <div class="flex items-center gap-2 text-[13px] font-medium text-emerald-700 dark:text-emerald-300">
                    <x-reicon name="check-circle" class="size-4 shrink-0" />
                    {{ __('Validation complete') }}
                </div>
                <x-forms.button type="button" @click="processDialogOpen = false">
                    {{ __('Close') }}
                </x-forms.button>
            </div>
        @elseif ($isInstalling)
            <section class="application-settings-section validation-installation-logs">
                <div class="application-settings-section-body">
                    <livewire:activity-monitor :header="__(':step installation logs', ['step' => __($installationStep)])" :showWaiting="false" />
                </div>
            </section>
        @endif

        @isset($error)
            <div
                class="rounded-[10px] border border-red-500/20 bg-red-500/[0.06] px-4 py-3 text-[13px] leading-5 text-red-700 dark:text-red-300">
                <div class="mb-1 flex items-center gap-2 text-[12px] font-semibold uppercase tracking-[0.06em]">
                    <x-reicon name="alert-circle" class="size-3.5 shrink-0" />
                    {{ __('Validation failed') }}
                </div>
                <div class="font-mono text-[12px] leading-5 whitespace-pre-line">{!! $error !!}</div>
            </div>
            <x-forms.button canGate="update" :canResource="$server" wire:click="retry">
                <x-reicon name="refresh" class="size-3.5" />
                {{ __('Retry validation') }}
            </x-forms.button>
        @endisset

        @if ($showSentinel && filled($sentinel_error) && blank($error))
            <div
                class="rounded-[10px] border border-red-500/20 bg-red-500/[0.06] px-4 py-3 text-[13px] leading-5 text-red-700 dark:text-red-300">
                <div class="mb-1 flex items-center gap-2 text-[12px] font-semibold uppercase tracking-[0.06em]">
                    <x-reicon name="alert-circle" class="size-3.5 shrink-0" />
                    {{ __('Sentinel installation failed') }}
                </div>
                <div class="font-mono text-[12px] leading-5 whitespace-pre-line">{{ $sentinel_error }}</div>
            </div>
            <x-forms.button canGate="update" :canResource="$server" wire:click="retrySentinelInstallation">
                <x-reicon name="refresh" class="size-3.5" />
                {{ __('Retry Sentinel installation') }}
            </x-forms.button>
        @endif
    @endif
</div>
