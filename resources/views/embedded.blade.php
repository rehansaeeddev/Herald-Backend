<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="shopify-api-key" content="{{ $apiKey }}">
    {{-- App Bridge must be the FIRST script, loaded synchronously from Shopify's CDN.
         It auto-injects the session token on same-origin fetch and provides the
         <ui-nav-menu> web component. --}}
    <script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>
    {{-- Polaris web components (<s-page>, <s-section>, …) — the UI toolkit. --}}
    <script src="https://cdn.shopify.com/shopifycloud/polaris.js"></script>
    <title>Herald</title>
    {{-- The React SPA (Vite). Loaded after the CDN scripts so App Bridge stays first. --}}
    @vite(['resources/js/app.tsx'])
</head>
<body>
    <div id="root"></div>
</body>
</html>
