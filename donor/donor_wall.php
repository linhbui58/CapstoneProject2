<?php
$pageTitle = 'Donor Wall';
$activePage = 'donor_wall';
require_once dirname(__DIR__) . '/includes/header.php';
requireRole('donor');

$db = getApplicationDB();
$db->query("ALTER TABLE donor_profiles
    ADD COLUMN IF NOT EXISTS public_profile_visible TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS public_display_name VARCHAR(100) NULL");

$ranking = $db->query("
    SELECT dp.public_display_name, u.name,
           COALESCE(SUM(d.amount),0) AS total_amount,
           COUNT(d.id) AS donation_count,
           dp.segment
    FROM donor_profiles dp
    JOIN users u ON u.id=dp.user_id
    JOIN donations d ON d.donor_id=u.id
    WHERE d.status='verified'
      AND d.is_anonymous=0
      AND dp.public_profile_visible=1
    GROUP BY dp.user_id, dp.public_display_name, u.name, dp.segment
    HAVING total_amount > 0
    ORDER BY total_amount DESC, donation_count DESC
    LIMIT 50
");

$segmentStyle = [
    'new' => ['New', '#dbeafe', '#1447c0', 'bi-person-plus-fill'],
    'repeat' => ['Repeat', '#dcfce7', '#15803d', 'bi-arrow-repeat'],
    'loyal' => ['Loyal', '#ede9fe', '#7c3aed', 'bi-heart-fill'],
    'high_value' => ['High Value', '#fef9c3', '#d97706', 'bi-star-fill'],
    'lapsed' => ['Lapsed', '#fee2e2', '#991b1b', 'bi-clock-history'],
];
?>

<div style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:20px;gap:16px;">
    <div>
        <h1 style="font-size:1.25rem;font-weight:750;color:#172033;margin:0 0 4px;">
            <i class="bi bi-trophy-fill text-warning me-2"></i>Donor Wall
        </h1>
        <p style="color:#64748b;font-size:.79rem;margin:0;">Public recognition for donors who opted in to display their name.</p>
    </div>
    <a href="<?= SITE_URL ?>/donor/impact_summary.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-sliders me-1"></i>My Recognition Settings
    </a>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width:85px;">Rank</th>
                        <th>Donor</th>
                        <th>Category</th>
                        <th>Verified Donations</th>
                        <th class="text-end">Contributed</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$ranking || $ranking->num_rows === 0): ?>
                    <tr><td colspan="5" class="text-center text-muted py-5">No donors have opted in to public recognition yet.</td></tr>
                <?php else: $rank=0; while ($d=$ranking->fetch_assoc()):
                    $rank++;
                    $displayName = trim((string)($d['public_display_name'] ?? ''));
                    if ($displayName === '') $displayName = (string)$d['name'];
                    [$segLabel,$segBg,$segColor,$segIcon] = $segmentStyle[$d['segment']] ?? $segmentStyle['new'];
                ?>
                    <tr>
                        <td>
                            <?php if ($rank <= 3): ?>
                                <span class="badge <?= $rank===1?'text-bg-warning':($rank===2?'text-bg-secondary':'text-bg-danger') ?>">#<?= $rank ?></span>
                            <?php else: ?>
                                <strong class="text-muted">#<?= $rank ?></strong>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <span class="rounded-circle d-inline-flex align-items-center justify-content-center bg-light border" style="width:36px;height:36px;font-weight:800;color:#475569;">
                                    <?= htmlspecialchars(mb_strtoupper(mb_substr($displayName,0,1,'UTF-8'),'UTF-8')) ?>
                                </span>
                                <strong><?= htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong>
                            </div>
                        </td>
                        <td><span class="badge" style="background:<?= $segBg ?>;color:<?= $segColor ?>;"><i class="bi <?= $segIcon ?> me-1"></i><?= $segLabel ?></span></td>
                        <td><?= (int)$d['donation_count'] ?></td>
                        <td class="text-end fw-bold"><?= formatCurrency($d['total_amount']) ?></td>
                    </tr>
                <?php endwhile; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
