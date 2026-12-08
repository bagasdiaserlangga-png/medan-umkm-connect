
<?php
$currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

$user = function_exists('current_user')
    ? current_user()
    : ($_SESSION['user'] ?? null);

$role = $user['role'] ?? 'guest';
$baseUrl = '/medan_umkm_connect';

$sellerProfileUrl = null;
if ($role === 'seller' && isset($pdo) && $pdo instanceof PDO) {
    $sellerProfileStmt = $pdo->prepare(
        "SELECT id FROM sellers WHERE user_id = ? LIMIT 1"
    );
    $sellerProfileStmt->execute([(int)($user['id'] ?? 0)]);
    $sellerProfileId = (int)$sellerProfileStmt->fetchColumn();

    if ($sellerProfileId > 0) {
        $sellerProfileUrl = $baseUrl . '/seller-profile.php?id=' . $sellerProfileId;
    }
}

$homeUrl = $role === 'admin'
    ? $baseUrl . '/admin/index.php'
    : $baseUrl . '/';

$navItems = [
    [
        'url' => $homeUrl,
        'icon' => '⌂',
        'label' => 'Beranda',
        'match' => [
            $baseUrl . '/',
            $baseUrl . '/index.php',
            $baseUrl . '/admin/index.php'
        ]
    ]
];

if ($role === 'admin') {

    $navItems[] = [
        'url' => $baseUrl . '/admin/products.php',
        'icon' => '▦',
        'label' => 'Katalog',
        'match' => [$baseUrl . '/admin/products.php']
    ];

    $navItems[] = [
        'url' => $baseUrl . '/messages.php',
        'icon' => '▤',
        'label' => 'Pengaduan',
        'match' => [$baseUrl . '/messages.php']
    ];

    $navItems[] = [
        'url' => $baseUrl . '/admin/dashboard.php',
        'icon' => '▣',
        'label' => 'Dashboard',
        'match' => [$baseUrl . '/admin/dashboard.php']
    ];

} elseif ($role === 'seller') {

    $navItems[] = [
        'url' => $baseUrl . '/seller/products.php',
        'icon' => '▦',
        'label' => 'Produk',
        'match' => [
            $baseUrl . '/seller/products.php'
        ]
    ];

    $navItems[] = [
        'url' => $baseUrl . '/messages.php',
        'icon' => '▤',
        'label' => 'Pesan',
        'match' => [$baseUrl . '/messages.php']
    ];

    $navItems[] = [
        'url' => $baseUrl . '/seller/dashboard.php',
        'icon' => '▣',
        'label' => 'Dashboard',
        'match' => [$baseUrl . '/seller/dashboard.php']
    ];

    if ($sellerProfileUrl !== null) {
        $navItems[] = [
            'url' => $sellerProfileUrl,
            'icon' => '♧',
            'label' => 'Profil Toko',
            'match' => [
                $baseUrl . '/seller-profile.php'
            ]
        ];
    }

} else {

    $navItems[] = [
        'url' => $baseUrl . '/catalog.php',
        'icon' => '▦',
        'label' => 'Katalog',
        'match' => [$baseUrl . '/catalog.php']
    ];

    $navItems[] = [
        'url' => $baseUrl . '/cart.php',
        'icon' => '🛒',
        'label' => 'Keranjang',
        'match' => [$baseUrl . '/cart.php']
    ];

    $navItems[] = [
        'url' => $baseUrl . '/orders.php',
        'icon' => '▤',
        'label' => 'Pesanan',
        'match' => [$baseUrl . '/orders.php']
    ];

    $navItems[] = [
        'url' => $baseUrl . '/messages.php',
        'icon' => '▤',
        'label' => 'Pesan',
        'match' => [$baseUrl . '/messages.php']
    ];
}

$navItems[] = [
    'url' => $baseUrl . '/auth/account.php',
    'icon' => '♙',
    'label' => 'Akun',
    'match' => [
        $baseUrl . '/auth/account.php',
        $baseUrl . '/buyer-profile.php'
    ]
];
?>

<footer class="site-footer">
    <span>© <?= date('Y') ?> Medan UMKM Connect</span>
    <span>Bangga Produk Lokal Medan</span>
</footer>

<nav class="mobile-nav" aria-label="Navigasi utama">

    <?php foreach ($navItems as $item): ?>

        <?php $selected = in_array($currentPath, $item['match'], true); ?>

        <a
            href="<?= e($item['url']) ?>"
            class="<?= $selected ? 'selected' : '' ?>"
            <?= $selected ? 'aria-current="page"' : '' ?>
        >
            <span class="nav-icon" aria-hidden="true">
                <?= e($item['icon']) ?>
            </span>

            <span class="nav-label">
                <?= e($item['label']) ?>
            </span>
        </a>

    <?php endforeach; ?>

</nav>

<script src="/medan_umkm_connect/assets/app.js"></script>
</body>
</html>

