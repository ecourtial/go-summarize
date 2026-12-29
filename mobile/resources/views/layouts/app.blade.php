<html>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, viewport-fit=cover">
        <title>App Name - @yield('title')</title>
    </head>
    <body style="margin:0; font-family: system-ui, -apple-system, Segoe UI, Roboto, Helvetica, Arial;">
        {{-- Safe area wrapper --}}
        <div class="safe-area">
            <main class="page">
                @yield('content')
            </main>
        </div>
        <style>
            html, body {
                height: 100%;
                margin: 0;
            }

            body {
                font-family: system-ui, -apple-system, Segoe UI, Roboto, Helvetica, Arial;
                background: #f5f6f8;
                overflow: hidden; /* <- critical: body no longer scrolls */
            }
            /* iOS notch safe areas */
            .safe-area {
                padding-top: env(safe-area-inset-top);
                padding-right: env(safe-area-inset-right);
                padding-bottom: env(safe-area-inset-bottom);
                padding-left: env(safe-area-inset-left);
                height: 100vh;
                height: 100dvh;
                box-sizing: border-box;
                background: #f5f6f8;
            }

            /* Page container: scrolls itself if the content is taller than the screen. */
            .page {
                height: 100%;
                overflow-y: auto;
                -webkit-overflow-scrolling: touch;
                display: flex;
                padding: 16px;
                box-sizing: border-box;
            }

            /* Centered when it fits; top-aligned (not cut off) when it overflows. */
            .page > * {
                margin: auto;
            }
        </style>
    </body>
</html>
