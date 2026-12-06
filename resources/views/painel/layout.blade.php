<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    @yield('cabecalho')
    <title>@yield('titulo', 'Painel') · Extrator Horus</title>
    {{-- CSS inline: o extrator roda no servidor do cliente sem Node nem build de front. --}}
    <style>
        :root {
            --indigo-50: #eef2ff; --indigo-100: #e0e7ff; --indigo-600: #4f46e5; --indigo-700: #4338ca; --indigo-900: #312e81;
            --amber-50: #fffbeb; --amber-200: #fde68a; --amber-800: #92400e;
            --verde-50: #ecfdf5; --verde-700: #047857;
            --vermelho-50: #fef2f2; --vermelho-200: #fecaca; --vermelho-700: #b91c1c;
            --n0: #ffffff; --n50: #f9fafb; --n100: #f3f4f6; --n200: #e5e7eb; --n300: #d1d5db; --n500: #6b7280; --n700: #374151; --n900: #111827;
            --mono: ui-monospace, "Cascadia Mono", "SFMono-Regular", Consolas, monospace;
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--n50); color: var(--n900); font: 14px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        a { color: var(--indigo-700); }
        .topo { background: var(--indigo-900); color: var(--n0); }
        .topo .conteudo { display: flex; align-items: center; gap: 16px; padding-top: 12px; padding-bottom: 12px; flex-wrap: wrap; }
        .marca { font-weight: 650; letter-spacing: .01em; margin-right: auto; }
        .marca span { opacity: .65; font-weight: 400; }
        .info { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; font-size: 12.5px; }
        .info .item { background: rgba(255,255,255,.1); border-radius: 6px; padding: 3px 8px; white-space: nowrap; }
        .info .item b { font-weight: 600; }
        .conteudo { max-width: 1180px; margin: 0 auto; padding: 0 20px; }
        main.conteudo { padding-top: 20px; padding-bottom: 40px; }
        h2 { font-size: 15px; margin: 28px 0 10px; font-weight: 650; }
        h2 small { font-weight: 400; color: var(--n500); font-size: 13px; margin-left: 6px; }
        .cartao { background: var(--n0); border: 1px solid var(--n200); border-radius: 10px; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: 12px; font-weight: 600; color: var(--n500); background: var(--n50); padding: 8px 12px; border-bottom: 1px solid var(--n200); white-space: nowrap; }
        td { padding: 10px 12px; border-bottom: 1px solid var(--n100); vertical-align: top; }
        tr:last-child td { border-bottom: 0; }
        .num { font-variant-numeric: tabular-nums; white-space: nowrap; }
        .fraco { color: var(--n500); font-size: 12.5px; }
        .cmd { font-family: var(--mono); font-size: 12px; color: var(--n500); }
        .selo { display: inline-block; font-size: 12px; font-weight: 600; border-radius: 999px; padding: 1px 9px; white-space: nowrap; }
        .selo.ok { background: var(--verde-50); color: var(--verde-700); }
        .selo.falhou, .selo.interrompida, .selo.travada { background: var(--vermelho-50); color: var(--vermelho-700); }
        .selo.rodando { background: var(--indigo-50); color: var(--indigo-700); }
        .selo.atrasada { background: var(--amber-50); color: var(--amber-800); }
        .selo.sem { background: var(--n100); color: var(--n500); }
        .faixa { border-radius: 10px; padding: 12px 16px; margin-bottom: 4px; border: 1px solid; }
        .faixa.alerta { background: var(--vermelho-50); border-color: var(--vermelho-200); color: var(--vermelho-700); }
        .faixa.alerta ul { margin: 6px 0 0; padding-left: 18px; }
        .faixa.tudo-certo { background: var(--verde-50); border-color: #a7f3d0; color: var(--verde-700); }
        .faixa.aviso { background: var(--indigo-50); border-color: var(--indigo-100); color: var(--indigo-900); }
        button { font: inherit; cursor: pointer; border-radius: 7px; border: 1px solid var(--n300); background: var(--n0); color: var(--n900); padding: 5px 12px; font-size: 13px; }
        button:hover { background: var(--n100); }
        button:focus-visible, input:focus-visible, summary:focus-visible { outline: 2px solid var(--indigo-600); outline-offset: 2px; }
        button.perigo { border-color: var(--vermelho-200); color: var(--vermelho-700); }
        button.perigo:hover { background: var(--vermelho-50); }
        button.primario { background: var(--indigo-600); border-color: var(--indigo-600); color: var(--n0); padding: 8px 16px; }
        button.primario:hover { background: var(--indigo-700); }
        .topo button { background: transparent; color: var(--n0); border-color: rgba(255,255,255,.3); padding: 3px 10px; font-size: 12.5px; }
        .topo button:hover { background: rgba(255,255,255,.1); }
        details summary { cursor: pointer; color: var(--n700); }
        details ul { margin: 6px 0 0; padding-left: 0; list-style: none; }
        details li { font-family: var(--mono); font-size: 12px; padding: 2px 0; color: var(--n700); overflow-wrap: anywhere; }
        details li.error, details li.critical { color: var(--vermelho-700); }
        details li.warning { color: var(--amber-800); }
        .grade { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .grade h2 { margin-top: 28px; }
        .rodape { color: var(--n500); font-size: 12.5px; margin-top: 28px; }
        .abas { display: flex; gap: 2px; overflow-x: auto; }
        .abas a { color: rgba(255,255,255,.75); text-decoration: none; padding: 8px 12px 9px; font-size: 13px; border-bottom: 2px solid transparent; white-space: nowrap; }
        .abas a:hover { color: var(--n0); }
        .abas a[aria-current="page"] { color: var(--n0); border-bottom-color: var(--n0); font-weight: 600; }
        .abas a:focus-visible, a:focus-visible { outline: 2px solid var(--indigo-100); outline-offset: 2px; }
        .rotulo { display: block; font-weight: 600; font-size: 13px; margin-bottom: 4px; }
        .campo, select.campo { width: 100%; font: inherit; padding: 7px 10px; border: 1px solid var(--n300); border-radius: 7px; background: var(--n0); color: var(--n900); }
        .campo:focus-visible { outline: 2px solid var(--indigo-600); outline-offset: 1px; }
        .ajuda { color: var(--n500); font-size: 12.5px; font-weight: 400; }
        .erro-campo { color: var(--vermelho-700); font-size: 13px; margin-top: 4px; }
        .bloco { background: var(--n0); border: 1px solid var(--n200); border-radius: 10px; padding: 16px 18px; margin-bottom: 14px; }
        .bloco h2 { margin: 0 0 10px; }
        .linha { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .linha .direita { margin-left: auto; }
        .marcador { display: flex; gap: 8px; align-items: flex-start; padding: 5px 0; cursor: pointer; }
        .marcador input { margin-top: 3px; }
        .colunas { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 2px 16px; }
        .numeros { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; }
        .numeros .bloco { margin: 0; }
        .numeros .valor { font-size: 24px; font-weight: 650; font-variant-numeric: tabular-nums; }
        .barra { height: 8px; background: var(--indigo-100); border-radius: 4px; }
        .barra > span { display: block; height: 100%; background: var(--indigo-600); border-radius: 4px; }
        .segredo { display: flex; gap: 8px; align-items: center; background: var(--n0); border: 1px solid var(--n300); border-radius: 7px; padding: 8px 10px; }
        .segredo code { flex: 1; font-family: var(--mono); font-size: 13px; overflow-wrap: anywhere; }
        pre.codigo { background: var(--n900); color: var(--n100); border-radius: 8px; padding: 12px 14px; font: 12px/1.5 var(--mono); overflow-x: auto; margin: 6px 0 0; }
        a.botao { display: inline-block; text-decoration: none; border-radius: 7px; border: 1px solid var(--n300); background: var(--n0); color: var(--n900); padding: 5px 12px; font-size: 13px; }
        a.botao:hover { background: var(--n100); }
        a.botao.primario { background: var(--indigo-600); border-color: var(--indigo-600); color: var(--n0); }
        a.botao.primario:hover { background: var(--indigo-700); }
        form.inline { display: inline; margin: 0; }
        .paginas { display: flex; gap: 8px; justify-content: flex-end; margin-top: 10px; }
        @media (max-width: 800px) {
            .grade { grid-template-columns: 1fr; }
            .some-celular { display: none; }
            td, th { padding: 8px; }
            .info .item { white-space: normal; }
            .conteudo { padding: 0 12px; }
        }
    </style>
</head>
<body>
@yield('corpo')
</body>
</html>
