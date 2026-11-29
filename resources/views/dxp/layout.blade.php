<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · DXP Lokal</title>
    <style>
        :root { color-scheme: dark; font: 16px/1.6 system-ui, sans-serif; background: #101818; color: #eef5ed; }
        * { box-sizing: border-box; }
        body { margin: 0; }
        header, main { max-width: 62rem; margin: auto; padding: 1.5rem; }
        header, .navigation { display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap; }
        header { border-bottom: 1px solid #354745; }
        section { margin: 1.25rem 0; padding: clamp(1rem, 4vw, 2rem); background: #192626; border: 1px solid #354745; border-radius: 1rem; }
        h1, h2 { margin: 0 0 .5rem; line-height: 1.18; }
        h1 { font-size: clamp(2rem, 6vw, 3.5rem); }
        p { margin: .5rem 0; }
        .balance { color: #b7fac5; font-size: clamp(2.5rem, 8vw, 4.5rem); line-height: 1.2; font-variant-numeric: tabular-nums; font-weight: 750; }
        .muted { color: #bccdc6; }
        .table-scroll { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; text-align: left; }
        th, td { padding: .75rem .9rem .75rem 0; border-bottom: 1px solid #354745; white-space: nowrap; }
        form { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(12rem, 100%), 1fr)); align-items: end; gap: 1rem; margin-top: 1rem; }
        label { display: grid; gap: .25rem; }
        a { color: #b7fac5; }
        input, select, button { width: 100%; min-height: 2.75rem; padding: .5rem .75rem; border-radius: .5rem; border: 1px solid #74908a; font: inherit; }
        input, select { background: #101818; color: #eef5ed; }
        button { background: #b7fac5; color: #10271a; font-weight: bold; cursor: pointer; }
        button:disabled { opacity: .7; cursor: wait; }
        :focus-visible { outline: 2px solid #b7fac5; outline-offset: 3px; }
        [role="alert"] { color: #ffc1b5; }
    </style>
</head>
<body>
    <header><strong>DXP Lokal</strong><span class="muted">Demonstrasi poin non-moneter · akun dummy</span></header>
    <main>@yield('content')</main>
</body>
</html>
