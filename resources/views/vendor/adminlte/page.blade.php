@extends('adminlte::master')

@inject('layoutHelper', 'JeroenNoten\LaravelAdminLte\Helpers\LayoutHelper')
@inject('preloaderHelper', 'JeroenNoten\LaravelAdminLte\Helpers\PreloaderHelper')

@section('classes_body', $layoutHelper->makeBodyClasses())

@section('body_data', $layoutHelper->makeBodyData())

@php
    // The footer is rendered when a 'footer' section is available, or when the
    // fixed footer layout is enabled (the layout reserves the related space).

    $fixedFooter = $layoutHelper->isFixedFooterEnabled();
@endphp

@push('css')
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <link rel="stylesheet" href="{{ asset('css/admin-layout.css') }}">
    <link rel="stylesheet" href="{{ asset('css/validation-modal.css') }}">
@endpush

@push('js')
    <script>window.RSUInitialValidationErrors = @json($errors->getMessages());</script>
    <script src="{{ asset('js/validation-modal.js') }}"></script>
    <script>
        window.RSUAuthSessionConfig = {
            heartbeatUrl: @json(route('session.heartbeat')),
            loginUrl: @json(route('login')),
            heartbeatInterval: 5 * 60 * 1000,
            activityWindow: 10 * 60 * 1000
        };
    </script>
    <script src="{{ asset('js/auth-session.js') }}"></script>
@endpush

@section('adminlte_css_pre')
    <script>
        (() => {
            const root = document.documentElement;
            let theme = 'light';

            try {
                const savedTheme = localStorage.getItem('rsu-theme');
                if (savedTheme === 'dark' || savedTheme === 'light') {
                    theme = savedTheme;
                } else if (window.matchMedia('(prefers-color-scheme: dark)').matches) {
                    theme = 'dark';
                }
            } catch (error) {
                if (window.matchMedia('(prefers-color-scheme: dark)').matches) {
                    theme = 'dark';
                }
            }

            root.classList.toggle('dark', theme === 'dark');
            root.setAttribute('data-bs-theme', theme);
        })();
    </script>
@stop

@section('body')
    {{-- Skip Links. The AdminLTE accessibility script injects its own English
         container when the document has no '.skip-links' element, so emitting
         a localized one here (as the first child of the body) replaces it.
         The script still stamps the '#main' and '#navigation' targets. --}}
    <div class="skip-links">
        <a href="#main" class="skip-link">{{ __('adminlte::adminlte.skip_to_content') }}</a>
        <a href="#navigation" class="skip-link">{{ __('adminlte::adminlte.skip_to_navigation') }}</a>
    </div>

    <div class="{{ $layoutHelper->makeWrapperClasses() }}">

        {{-- Preloader Animation (fullscreen mode) --}}
        @if($preloaderHelper->isPreloaderEnabled())
            @include('adminlte::partials.common.preloader')
        @endif

        {{-- Top Navbar --}}
        @if($layoutHelper->isLayoutTopnavEnabled())
            @include('adminlte::partials.navbar.navbar-layout-topnav')
        @else
            @include('adminlte::partials.navbar.navbar')
        @endif

        {{-- Left Main Sidebar --}}
        @if(!$layoutHelper->isLayoutTopnavEnabled())
            @include('adminlte::partials.sidebar.left-sidebar')
        @endif

        {{-- Content Wrapper --}}
        @empty($iFrameEnabled)
            @include('adminlte::partials.cwrapper.cwrapper-default')
        @else
            @include('adminlte::partials.cwrapper.cwrapper-iframe')
        @endempty

        {{-- Footer --}}
        @if($fixedFooter || View::hasSection('footer'))
            @include('adminlte::partials.footer.footer')
        @endif

        {{-- Right Sidebar (Bootstrap offcanvas) --}}
        @if($layoutHelper->isRightSidebarEnabled())
            @include('adminlte::partials.sidebar.right-sidebar')
        @endif

    </div>
@stop

{{-- Note the stacks are yielded after the body section, otherwise the
     content pushed from the body (for example by the iframe mode) would be
     snapshotted before it exists. --}}

@section('adminlte_css')
    @stack('css')
    @yield('css')
    <link rel="stylesheet" href="{{ asset('css/dark-mode.css') }}">
@stop

@section('adminlte_js')
    @stack('js')
    @yield('js')
@stop
