<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="shopify-api-key" content="{{ $apiKey }}">
    {{-- App Bridge must be the first script, loaded synchronously from Shopify's CDN. --}}
    <script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>
    <script src="https://cdn.shopify.com/shopifycloud/polaris.js"></script>
    <title>Herald</title>
</head>
<body>
    {{--
        Temporary shell for Phase 1: proves the embedded auth works end to end.
        The React frontend replaces this body later.
    --}}
    <s-page heading="Herald">
        <s-section heading="Backend connection">
            <s-paragraph id="herald-status">Checking the Laravel backend…</s-paragraph>
        </s-section>
    </s-page>

    <script>
        // App Bridge adds "Authorization: Bearer <session token>" to same-origin fetch calls.
        fetch('/api/herald/shop')
            .then(async (response) => {
                const body = await response.json().catch(() => ({}));
                if (!response.ok) {
                    throw new Error(body.message || `HTTP ${response.status}`);
                }
                return body;
            })
            .then(({ shop }) => {
                document.getElementById('herald-status').textContent =
                    `Connected: ${shop.domain} (scopes: ${shop.scopes || 'none'})`;
            })
            .catch((error) => {
                document.getElementById('herald-status').textContent =
                    `Backend call failed: ${error.message}`;
            });
    </script>
</body>
</html>
