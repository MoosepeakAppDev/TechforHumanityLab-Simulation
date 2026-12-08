<?php
// Heartbeat: keeps an open tab's session alive (the cookie expiry slides on
// every request) and lets the page notice early if it has been signed out.
require __DIR__ . '/../../includes/api.php';

[$pdo, $user] = apiBootstrap();
$csrf = csrfToken();
apiReleaseSession();
apiJson(['ok' => true, 'csrf' => $csrf, 'idle_timeout' => appSessionIdleTimeout()]);
