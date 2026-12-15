<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title ?? __('提示') }} | {{ config('app.name', 'Laravel') }}</title>
    <style>
        :root {
            --err-bg-1: #5b86e5;
            --err-bg-2: #764ba2;
            --err-bg-3: #4158d0;
            --err-bg-4: #9d50bb;
            --err-ink: #ffffff;
            --err-card: rgba(255, 255, 255, .14);
            --err-card-line: rgba(255, 255, 255, .24);
        }

        *,
        *::before,
        *::after {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        html,
        body {
            height: 100%;
            width: 100%;
        }

        body {
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: "Microsoft YaHei", "PingFang SC", Arial, sans-serif;
            color: var(--err-ink);
            background: linear-gradient(-45deg, var(--err-bg-1), var(--err-bg-2), var(--err-bg-3), var(--err-bg-4));
            background-size: 400% 400%;
            animation: errBgFlow 14s ease infinite;
            overflow: hidden;
        }

        @keyframes errBgFlow {
            0% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
            100% { background-position: 0% 50%; }
        }

        .message-box {
            position: relative;
            min-width: min(340px, calc(100vw - 32px));
            max-width: 560px;
            padding: 44px 52px;
            text-align: center;
            font-size: 24px;
            line-height: 1.5;
            font-weight: 500;
            color: var(--err-ink);
            background: var(--err-card);
            border: 1px solid var(--err-card-line);
            border-radius: 20px;
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            box-shadow: 0 15px 35px rgba(0, 0, 0, .18), 0 0 40px rgba(120, 119, 198, .3);
        }

        .message-box img {
            display: block;
            width: 56px;
            height: 56px;
            margin: 0 auto 18px;
            filter: brightness(0) invert(1);
        }

        .message-box span {
            text-shadow: 0 0 10px rgba(255, 255, 255, .3), 0 0 20px rgba(255, 255, 255, .12);
            word-break: break-word;
        }

        @media (prefers-reduced-motion: reduce) {
            body,
            .message-box img {
                animation: none;
            }
        }
    </style>
</head>
<body>
    <main class="message-box" role="alert" aria-live="assertive">
        @if (! empty($image))
            <img src="{{ $image }}" alt="" aria-hidden="true">
        @endif
        <span>{{ $message ?? __('提示') }}</span>
    </main>
</body>
</html>
