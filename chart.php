<?php
/**
 * Price History Chart Page
 * 
 * Displays an interactive price history chart using Chart.js (CDN)
 * for a specific item.
 */

require_once __DIR__ . '/db.php';
requireAuth();

// Get item ID from query string
$itemId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$itemId) {
    die('Invalid item ID');
}

// Fetch item details
$item = dbFetchOne("SELECT * FROM items WHERE id = ?", [$itemId]);

if (!$item) {
    die('Item not found');
}

// Fetch all price snapshots for this item
$snapshots = dbFetchAll("""
    SELECT 
        current_price,
        original_price,
        was_price,
        discount_percent,
        scraped_at
    FROM price_snapshots
    WHERE item_id = ?
    ORDER BY scraped_at ASC
""", [$itemId]);

// Prepare data for Chart.js
$labels = [];
$currentPrices = [];
$originalPrices = [];
$wasPrices = [];

foreach ($snapshots as $snapshot) {
    $labels[] = date('M d, Y', strtotime($snapshot['scraped_at']));
    $currentPrices[] = (float)$snapshot['current_price'];
    $originalPrices[] = $snapshot['original_price'] ? (float)$snapshot['original_price'] : null;
    $wasPrices[] = $snapshot['was_price'] ? (float)$snapshot['was_price'] : null;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Price History - <?= e($item['title']) ?></title>
    <!-- Chart.js CDN -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        * { box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, sans-serif; margin: 0; padding: 20px; background: #f5f5f5; }
        .container { max-width: 1200px; margin: 0 auto; }
        
        /* Header */
        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 10px; }
        h1 { color: #333; margin: 0; font-size: 1.5em; }
        .back-link { color: #3498db; text-decoration: none; padding: 10px 20px; background: white; border-radius: 4px; }
        .back-link:hover { background: #ecf0f1; }
        
        /* Product info */
        .product-info { background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .product-title { font-size: 1.3em; margin: 0 0 10px 0; color: #333; }
        .product-meta { color: #666; font-size: 0.9em; }
        .product-meta a { color: #3498db; }
        
        /* Stats grid */
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 15px; margin-bottom: 20px; }
        .stat-box { background: white; padding: 15px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); text-align: center; }
        .stat-value { font-size: 1.5em; font-weight: bold; color: #3498db; }
        .stat-label { color: #666; font-size: 0.85em; margin-top: 5px; }
        
        /* Chart container */
        .chart-container { background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); position: relative; height: 500px; }
        
        /* Data table */
        .data-table { margin-top: 20px; background: white; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); overflow: hidden; }
        .data-table table { width: 100%; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #eee; }
        .data-table th { background: #34495e; color: white; }
        .data-table tr:hover { background: #f8f9fa; }
        
        /* Responsive */
        @media (max-width: 768px) {
            .header { flex-direction: column; align-items: stretch; }
            .chart-container { height: 400px; }
        }
    </style>
</head>
<body>
    <div class="container">
        <!-- Header -->
        <div class="header">
            <h1>📊 Price History</h1>
            <a href="index.php" class="back-link">← Back to Dashboard</a>
        </div>
        
        <!-- Product Info -->
        <div class="product-info">
            <h2 class="product-title"><?= e($item['title']) ?></h2>
            <div class="product-meta">
                <strong>ASIN:</strong> <?= e($item['asin']) ?> | 
                <strong>Category:</strong> <?= e($item['category']) ?> | 
                <a href="<?= e($item['url']) ?>" target="_blank">View on Store →</a>
            </div>
        </div>
        
        <!-- Statistics -->
        <div class="stats-grid">
            <?php
            $currentPrice = !empty($currentPrices) ? end($currentPrices) : 0;
            $lowestPrice = !empty($currentPrices) ? min($currentPrices) : 0;
            $highestPrice = !empty($currentPrices) ? max($currentPrices) : 0;
            $avgPrice = !empty($currentPrices) ? array_sum($currentPrices) / count($currentPrices) : 0;
            $latestDiscount = !empty($snapshots) ? end($snapshots)['discount_percent'] : 0;
            ?>
            <div class="stat-box">
                <div class="stat-value">$<?= number_format($currentPrice, 2) ?></div>
                <div class="stat-label">Current Price</div>
            </div>
            <div class="stat-box">
                <div class="stat-value">$<?= number_format($lowestPrice, 2) ?></div>
                <div class="stat-label">Lowest Ever</div>
            </div>
            <div class="stat-box">
                <div class="stat-value">$<?= number_format($highestPrice, 2) ?></div>
                <div class="stat-label">Highest Ever</div>
            </div>
            <div class="stat-box">
                <div class="stat-value">$<?= number_format($avgPrice, 2) ?></div>
                <div class="stat-label">Average Price</div>
            </div>
            <div class="stat-box">
                <div class="stat-value"><?= number_format($latestDiscount, 1) ?>%</div>
                <div class="stat-label">Current Discount</div>
            </div>
            <div class="stat-box">
                <div class="stat-value"><?= count($snapshots) ?></div>
                <div class="stat-label">Data Points</div>
            </div>
        </div>
        
        <!-- Chart -->
        <div class="chart-container">
            <canvas id="priceChart"></canvas>
        </div>
        
        <!-- Data Table -->
        <div class="data-table">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Current Price</th>
                        <th>Original Price</th>
                        <th>Was Price</th>
                        <th>Discount %</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_reverse($snapshots) as $snapshot): ?>
                        <tr>
                            <td><?= date('Y-m-d H:i', strtotime($snapshot['scraped_at'])) ?></td>
                            <td>$<?= number_format($snapshot['current_price'], 2) ?></td>
                            <td><?= $snapshot['original_price'] ? '$' . number_format($snapshot['original_price'], 2) : '—' ?></td>
                            <td><?= $snapshot['was_price'] ? '$' . number_format($snapshot['was_price'], 2) : '—' ?></td>
                            <td><?= number_format($snapshot['discount_percent'], 1) ?>%</td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    
    <script>
        // Chart.js configuration
        const ctx = document.getElementById('priceChart').getContext('2d');
        
        const data = {
            labels: <?= json_encode($labels) ?>,
            datasets: [
                {
                    label: 'Current Price',
                    data: <?= json_encode($currentPrices) ?>,
                    borderColor: '#e74c3c',
                    backgroundColor: 'rgba(231, 76, 60, 0.1)',
                    borderWidth: 2,
                    fill: true,
                    tension: 0.3,
                    pointRadius: 3,
                    pointHoverRadius: 5
                },
                <?php if (array_filter($originalPrices)): ?>
                {
                    label: 'Original Price',
                    data: <?= json_encode($originalPrices) ?>,
                    borderColor: '#3498db',
                    borderWidth: 2,
                    borderDash: [5, 5],
                    fill: false,
                    tension: 0.3,
                    pointRadius: 0,
                    pointHoverRadius: 0
                },
                <?php endif; ?>
                <?php if (array_filter($wasPrices)): ?>
                {
                    label: 'Was Price',
                    data: <?= json_encode($wasPrices) ?>,
                    borderColor: '#27ae60',
                    borderWidth: 2,
                    borderDash: [2, 2],
                    fill: false,
                    tension: 0.3,
                    pointRadius: 0,
                    pointHoverRadius: 0
                },
                <?php endif; ?>
            ]
        };
        
        const config = {
            type: 'line',
            data: data,
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: 'index',
                    intersect: false,
                },
                plugins: {
                    title: {
                        display: true,
                        text: 'Price History Over Time',
                        font: { size: 16 }
                    },
                    legend: {
                        display: true,
                        position: 'top',
                    },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                let label = context.dataset.label || '';
                                if (label) {
                                    label += ': ';
                                }
                                if (context.parsed.y !== null) {
                                    label += '$' + context.parsed.y.toFixed(2);
                                }
                                return label;
                            }
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: false,
                        ticks: {
                            callback: function(value) {
                                return '$' + value.toFixed(2);
                            }
                        }
                    },
                    x: {
                        ticks: {
                            maxRotation: 45,
                            minRotation: 45
                        }
                    }
                }
            }
        };
        
        new Chart(ctx, config);
    </script>
</body>
</html>
