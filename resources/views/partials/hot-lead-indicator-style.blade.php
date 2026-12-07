<style>
    .hot-lead-dot {
        display: inline-block;
        width: 9px;
        height: 9px;
        margin-inline-start: 6px;
        vertical-align: middle;
        border: 1px solid #a16207;
        border-radius: 50%;
        background: #facc15;
        animation: hot-lead-blink 1.4s ease-in-out infinite;
    }

    @keyframes hot-lead-blink {
        0%, 100% { opacity: 1; }
        50% { opacity: 0.25; }
    }

    @media (prefers-reduced-motion: reduce) {
        .hot-lead-dot { animation: none; }
    }
</style>