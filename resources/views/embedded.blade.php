<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="shopify-api-key" content="{{ $apiKey }}">
    {{-- Which frontend + backend pair is live (two repos). --}}
    <meta name="herald-frontend" content="{{ $frontendSha }}">
    <meta name="herald-backend" content="{{ $backendSha }}">
    {{-- App Bridge must be the FIRST script, loaded synchronously from Shopify's
         CDN. It auto-injects the session token on same-origin fetch and provides
         the <ui-nav-menu> web component. --}}
    <script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>
    {{-- Polaris web components (<s-page>, <s-section>, …). --}}
    <script src="https://cdn.shopify.com/shopifycloud/polaris.js"></script>
    <title>Herald</title>
    {{-- The React SPA, built in the Herald repo and copied into public/frontend. --}}
    @foreach ($css as $href)
        <link rel="stylesheet" href="{{ $href }}">
    @endforeach
    <script type="module" src="{{ $js }}"></script>
</head>
<body>
    <div id="root"></div>
</body>
</html>
