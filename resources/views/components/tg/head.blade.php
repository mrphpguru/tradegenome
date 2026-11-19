{{-- The app design (doc 83) in the journal: the same fonts and per-device dark / light choice as Sentinel (dark by default). --}}
<script>try { document.documentElement.dataset.theme = localStorage.getItem("tg.theme") || "dark"; } catch (e) { document.documentElement.dataset.theme = "dark"; }</script>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600;700&family=Geist+Mono:wght@400;500;600&display=swap">
<link rel="stylesheet" href="{{ asset('css/tg-journal.css') }}">
