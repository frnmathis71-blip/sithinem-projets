@props(['kind' => 'bowl'])
{{-- Small drawings for empty pages, in the site colours (decorative). --}}
<svg {{ $attributes->merge(['class' => 'empty-art']) }} viewBox="0 0 160 120" aria-hidden="true" focusable="false">
    <ellipse cx="80" cy="106" rx="54" ry="7" fill="#263f3214"/>
    @switch($kind)
        @case('bag')
            <path d="M44 42h72l-6 60H50z" fill="#f5efdc" stroke="#263f32" stroke-width="2.5" stroke-linejoin="round"/>
            <path d="M62 50V38a18 18 0 0 1 36 0v12" fill="none" stroke="#263f32" stroke-width="2.5" stroke-linecap="round"/>
            <path d="M80 86c-10-4-14-14-10-24 10 2 16 10 10 24zm0 0c4-8 10-12 18-12-2 8-8 12-18 12z" fill="#6c8253"/>
            <circle cx="62" cy="50" r="2.5" fill="#263f32"/><circle cx="98" cy="50" r="2.5" fill="#263f32"/>
            @break
        @case('calendar')
            <rect x="40" y="30" width="80" height="70" rx="10" fill="#fffdf8" stroke="#263f32" stroke-width="2.5"/>
            <path d="M40 48h80" stroke="#263f32" stroke-width="2.5"/><rect x="40" y="30" width="80" height="18" rx="10" fill="#e3e6cf"/>
            <path d="M58 22v16M102 22v16" stroke="#263f32" stroke-width="2.5" stroke-linecap="round"/>
            <path d="M92 66a13 13 0 1 1-12-12 10 10 0 0 0 12 12z" fill="#c98a2c" opacity=".85"/>
            <circle cx="62" cy="88" r="2" fill="#b94a28"/><circle cx="72" cy="88" r="2" fill="#b94a28"/>
            @break
        @case('receipt')
            <path d="M50 20h60v80l-7.5-6-7.5 6-7.5-6-7.5 6-7.5-6-7.5 6-7.5-6-7.5 6z" fill="#fffdf8" stroke="#263f32" stroke-width="2.5" stroke-linejoin="round"/>
            <path d="M62 40h36M62 52h28M62 64h32" stroke="#c1c8a6" stroke-width="4" stroke-linecap="round"/>
            <circle cx="104" cy="78" r="13" fill="#6c8253"/><path d="m98 78 4 4 8-8" fill="none" stroke="#fff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @default
            <path d="M58 28c-4 6 4 10 0 16M80 22c-4 6 4 10 0 16M102 28c-4 6 4 10 0 16" fill="none" stroke="#9bba80" stroke-width="2.5" stroke-linecap="round"/>
            <path d="M30 58h100a50 44 0 0 1-100 0z" fill="#f5efdc" stroke="#263f32" stroke-width="2.5" stroke-linejoin="round"/>
            <path d="M42 70h76" stroke="#b94a28" stroke-width="3" stroke-linecap="round" opacity=".7"/>
            <path d="M104 18l-30 44M118 22l-36 40" stroke="#263f32" stroke-width="3" stroke-linecap="round"/>
    @endswitch
</svg>
