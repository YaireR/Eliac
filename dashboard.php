<?php
require __DIR__ . "/includes/config.php";

//Anyone can search. Logging in is only needed for account and manage pages.
$loggedIn = isset($_SESSION['customerid']);
require __DIR__ . "/auth.php";

$account = current_account($pdo);
$canManage = $account && in_array($account['role'], ['admin', 'store'], true);

//Shopping lists for the "Add to list" control
$myLists = [];
$listFlash = null;
if ($account) {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    $stmt = $pdo->prepare("SELECT shoppinglistid, listname 
    FROM shoppinglist 
    WHERE customerid = ? 
    ORDER BY listname");
    $stmt->execute([$account['customerid']]);
    $myLists = $stmt->fetchAll();
    $listFlash = $_SESSION['list_flash'] ?? null;
    unset($_SESSION['list_flash']);
}

//Filters
$q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$categoryId = (int)filter_input(INPUT_GET, 'category', FILTER_VALIDATE_INT);
$avoid = array_values(array_filter((array)($_GET['allergens'] ?? []), 'is_string'));
$storeIds = array_values(array_filter(array_map('intval', array_filter((array)($_GET['stores'] ?? []), 'is_string'))));
$glutenFree = isset($_GET['glutenfree']);

//A specific ingredient to watch for, such as "peanut"
$ingredient = isset($_GET['ingredient']) && is_string($_GET['ingredient']) ? trim(mb_substr($_GET['ingredient'], 0, 100)) : '';

//Highlight the product if it contains the allergen
$mode = isset($_GET['mode']) && in_array($_GET['mode'], ['highlight', 'only'], true) ? $_GET['mode'] : 'hide';
$watching = $avoid || $ingredient !== '';

//Sidebar
$categories = $pdo->query("SELECT categoryid, categoryname, parentcategoryid
     FROM productcategory ORDER BY categoryname")->fetchAll();
$allergens = $pdo->query("SELECT allergenname FROM allergen ORDER BY allergenname")->fetchAll();
$stores = $pdo->query("SELECT storeid, storename FROM store ORDER BY storename")->fetchAll();

$where = [];
$params = [];
$marks = fn(array $a) => implode(',', array_fill(0, count($a), '?'));

//Words to look for in the ingredients of each avoided allergen: its name plus the
//comma-separated "keywords" saved for it in the allergen table
$avoidTerms = [];
if ($avoid) {
    $stmt = $pdo->prepare("SELECT allergenname, keywords FROM allergen WHERE allergenname IN ({$marks($avoid)})");
    $stmt->execute($avoid);
    foreach ($stmt->fetchAll() as $row) {
        $words = array_merge([$row['allergenname']], preg_split('/[,;]/', (string)$row['keywords']));
        $words = array_map(fn($w) => mb_strtolower(trim($w)), $words);
        $avoidTerms[$row['allergenname']] = array_values(array_unique(array_filter($words, fn($w) => mb_strlen($w) >= 3)));
    }
}

if ($q !== '') {
    $where[] = "(p.description LIKE ? OR p.productupc = ? OR m.manufacturername LIKE ?)";
    $like = '%' . addcslashes($q, '%_\\') . '%';
    array_push($params, $like, $q, $like);
}

if ($categoryId > 0) {
    //Include subcategories
    $where[] = "p.categoryid IN (
        WITH RECURSIVE tree AS (
            SELECT categoryid FROM productcategory WHERE categoryid = ?
            UNION ALL
            SELECT pc.categoryid FROM productcategory pc
            JOIN tree t ON pc.parentcategoryid = t.categoryid
        )
        SELECT categoryid FROM tree)";
    $params[] = $categoryId;
}

if ($watching && $mode !== 'highlight') {
    //Products that contain an avoided allergen (or "may contain" it) or the ingredient
    $hazard = [];
    if ($avoid) {
        $hazard[] = "EXISTS (SELECT * FROM allergenproduct ap
                WHERE ap.productupc = p.productupc AND ap.allergenname IN ({$marks($avoid)}))";
        array_push($params, ...$avoid);
        //...or lists one of its keywords as an ingredient
        $words = array_merge(...array_values($avoidTerms) ?: [[]]);
        if ($words) {
            $like = implode(' OR ', array_fill(0, count($words), 'ing2.ingredient LIKE ?'));
            $hazard[] = "EXISTS (SELECT * FROM ingredients ing2
                WHERE ing2.productupc = p.productupc AND ($like))";
            foreach ($words as $w) {
                $params[] = '%' . addcslashes($w, '%_\\') . '%';
            }
        }
    }
    if ($ingredient !== '') {
        $hazard[] = "EXISTS (SELECT * FROM ingredients ing
                WHERE ing.productupc = p.productupc AND ing.ingredient LIKE ?)";
        $params[] = '%' . addcslashes($ingredient, '%_\\') . '%';
    }
    $hazard = '(' . implode(' OR ', $hazard) . ')';
    $where[] = $mode === 'hide' ? "NOT $hazard" : $hazard;
}

//"highlight" keeps every product and marks the matching ones further down
if ($glutenFree) {
    $where[] = "p.glutenfree";
}

if ($storeIds) {
    $where[] = "EXISTS (SELECT * FROM storeinventory si
                WHERE si.productupc = p.productupc AND si.storeid IN ({$marks($storeIds)}))";
    array_push($params, ...$storeIds);
}

$sql = "SELECT p.productupc, p.description, p.glutenfree, c.categoryname, m.manufacturername
        FROM product p
        JOIN productcategory c ON c.categoryid = p.categoryid
        JOIN manufacturer m ON m.manufacturerid = p.manufacturerid";
if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY p.description LIMIT 100";

$searched = $q !== '' || $categoryId > 0 || $watching || $storeIds || $glutenFree;
$products = [];
if ($searched) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $products = $stmt->fetchAll();
}

//Allergens, ingredients and prices for each product 
$allergenStmt = $pdo->prepare(
    "SELECT allergenname, warninglabel FROM allergenproduct
    WHERE productupc = ? ORDER BY allergenname"
);
$ingredientStmt = $pdo->prepare(
    "SELECT ingredient FROM ingredients
    WHERE productupc = ? ORDER BY ingredient"
);
$priceSql = "SELECT s.storeid, s.storename, si.price, si.lastupdated
             FROM storeinventory si
             JOIN store s ON s.storeid = si.storeid
             WHERE si.productupc = ?";
if ($storeIds) {
    $priceSql .= " AND si.storeid IN ({$marks($storeIds)})";
}
$priceStmt = $pdo->prepare($priceSql . " ORDER BY si.price");
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Eliac Dashboard</title>

    <link rel="stylesheet" href="css/dashboard.css">
    <link rel="stylesheet" href="css/footer.css">
    <link rel="stylesheet" href="css/header.css">
</head>

<body>
    <header>
        <div class="left-header">
            <button id="menuBtn">=</button>
            <h1><a href="dashboard.php">Eliac</a></h1>
        </div>

        <nav>
            <ul>
                <?php if ($loggedIn): ?>
                    <?php if ($canManage): ?>
                        <li><a href="manage.php">Manage</a></li>
                    <?php endif; ?>
                    <li><a href="shopping_list.php">Lists</a></li>
                    <li><a href="profile.php">My Account</a></li>
                    <li><a href="logout.php">Sign Out</a></li>
                <?php else: ?>
                    <li><a href="register.php">Sign Up</a></li>
                    <li><a href="login.php">Log In</a></li>
                <?php endif; ?>
            </ul>
        </nav>
    </header>

    <hr>

    <!--Sidebar-->
    <aside class="sidebar" id="sidebar">
        <form method="get" action="dashboard.php">

            <input type="text" name="q" value="<?= e($q) ?>" placeholder="Search products..." class="sidebar-search">

            <button type="button" class="dropdown-btn">Categories</button>

            <div class="category-content">
                <label><input type="radio" name="category" value="0" <?= $categoryId === 0 ? 'checked' : '' ?>> All</label>
                <?php foreach ($categories as $c): ?>
                    <label>
                        <input type="radio" name="category" value="<?= e($c['categoryid']) ?>"
                            <?= $categoryId === (int)$c['categoryid'] ? 'checked' : '' ?>>
                        <?= e($c['categoryname']) ?>
                    </label>
                <?php endforeach; ?>
            </div>

            <h3>Avoid Allergens</h3>
            <?php foreach ($allergens as $a): ?>
                <label>
                    <input type="checkbox" name="allergens[]" value="<?= e($a['allergenname']) ?>"
                        <?= in_array($a['allergenname'], $avoid, true) ? 'checked' : '' ?>>
                    <?= e($a['allergenname']) ?>
                </label>
            <?php endforeach; ?>

            <h3>Avoid Ingredient</h3>
            <input type="text" name="ingredient" value="<?= e($ingredient) ?>" placeholder="e.g. peanut, soy lecithin" maxlength="100" class="sidebar-search" aria-label="Ingredient to avoid">

            <h3>Products with these</h3>
            <label><input type="radio" name="mode" value="hide" <?= $mode === 'hide' ? 'checked' : '' ?>> Hide Allergens</label>
            <label><input type="radio" name="mode" value="highlight" <?= $mode === 'highlight' ? 'checked' : '' ?>> Show all</label>
            <label><input type="radio" name="mode" value="only" <?= $mode === 'only' ? 'checked' : '' ?>> Show only Allergens</label>

            <label><input type="checkbox" name="glutenfree" value="1" <?= $glutenFree ? 'checked' : '' ?>> Gluten-free only</label>


            <h3>Stores</h3>
            <?php foreach ($stores as $s): ?>
                <label>
                    <input type="checkbox" name="stores[]" value="<?= e($s['storeid']) ?>"
                        <?= in_array((int)$s['storeid'], $storeIds, true) ? 'checked' : '' ?>>
                    <?= e($s['storename']) ?>
                </label>
            <?php endforeach; ?>

            <button type="submit">Apply Filters</button>
            <a href="dashboard.php">Clear</a>
        </form>
    </aside>

    <main class="dashboard-content">

        <form method="get" action="dashboard.php" class="search-bar" role="search">
            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search by product name, brand or UPC..." aria-label="Search products">
            <?php //Keep the sidebar filters when searching from here 
            ?>
            <?php if ($categoryId > 0): ?>
                <input type="hidden" name="category" value="<?= e($categoryId) ?>">
            <?php endif; ?>
            <?php foreach ($avoid as $a): ?>
                <input type="hidden" name="allergens[]" value="<?= e($a) ?>">
            <?php endforeach; ?>
            <?php foreach ($storeIds as $id): ?>
                <input type="hidden" name="stores[]" value="<?= e($id) ?>">
            <?php endforeach; ?>
            <?php if ($glutenFree): ?>
                <input type="hidden" name="glutenfree" value="1">
            <?php endif; ?>
            <?php if ($ingredient !== ''): ?>
                <input type="hidden" name="ingredient" value="<?= e($ingredient) ?>">
            <?php endif; ?>
            <?php if ($mode !== 'hide'): ?>
                <input type="hidden" name="mode" value="<?= e($mode) ?>">
            <?php endif; ?>
            <button type="submit">Search</button>
        </form>

        <?php if ($watching || $storeIds || $categoryId > 0 || $glutenFree): ?>
            <p>Sidebar filters are on. <a href="<?= e('dashboard.php' . ($q !== '' ? '?' . http_build_query(['q' => $q]) : '')) ?>">Clear filters</a></p>
        <?php endif; ?>

        <?php if (isset($_GET['reset_password'])): ?>
            <p style="color:green;">Password reset successfully!</p>
        <?php endif; ?>

        <?php if (!$searched): ?>
            <h2>Welcome to Eliac<?= $loggedIn ? ', ' . e($_SESSION['customerusername'] ?? '') : '' ?></h2>
        <?php endif; ?>
        <?php if ($searched): ?>
            <p><?= count($products) === 100 ? 'Showing the first 100 matches. Narrow your search to see others.' : count($products) . ' product(s) found.' ?> Always check the package label before buying.</p>
        <?php else: ?>
            <p>Search or pick a filter to see products.</p>
        <?php endif; ?>
        <?php foreach ($products as $p): ?>
            <?php
            $allergenStmt->execute([$p['productupc']]);
            $found = [];
            $traces = [];
            foreach ($allergenStmt->fetchAll() as $row) {
                if ($row['warninglabel']) {
                    $found[] = $row['allergenname'];
                } else {
                    $traces[] = $row['allergenname'];
                }
            }

            $ingredientStmt->execute([$p['productupc']]);
            $ingredients = $ingredientStmt->fetchAll(PDO::FETCH_COLUMN);

            $priceStmt->execute(array_merge([$p['productupc']], $storeIds));
            $prices = $priceStmt->fetchAll();

            //Why this product matches what the person is avoiding
            $reasons = [];
            foreach ($avoid as $name) {
                if (in_array($name, $found, true)) {
                    $reasons[] = 'contains ' . $name;
                } elseif (in_array($name, $traces, true)) {
                    $reasons[] = 'may contain ' . $name;
                } else {
                    //Not declared, but is it in the ingredient list?
                    foreach ($ingredients as $item) {
                        foreach ($avoidTerms[$name] ?? [] as $word) {
                            if (mb_stripos($item, $word) !== false) {
                                $reasons[] = $name . ' in ingredients: ' . $item;
                                break 2;
                            }
                        }
                    }
                }
            }
            if ($ingredient !== '') {
                foreach ($ingredients as $item) {
                    if (mb_stripos($item, $ingredient) !== false) {
                        $reasons[] = 'ingredient: ' . $item;
                    }
                }
            }
            $flagged = $mode !== 'hide' && $watching && ($reasons || $mode === 'only');
            ?>
            <article class="product<?= $flagged ? ' warn' : '' ?>" id="p-<?= e($p['productupc']) ?>">
                <h3><?= e($p['description']) ?></h3>
                <!--Show Warning-->
                <?php if ($flagged): ?>
                    <p class="warn-note"><strong>&#9888; Matches what you're avoiding:</strong> <?= e(implode('; ', $reasons) ?: 'check the label') ?></p>
                <?php endif; ?>
                <p><?= e($p['manufacturername']) ?> | <?= e($p['categoryname']) ?> | UPC <?= e($p['productupc']) ?></p>
                <p><strong>Allergens:</strong> <?= $found ? e(implode(', ', $found)) : 'None detected (check the label)' ?></p>
                <?php if ($traces): ?>
                    <p><strong>May contain:</strong> <?= e(implode(', ', $traces)) ?></p>
                <?php endif; ?>
                <p><strong>Gluten-free:</strong> <?= $p['glutenfree'] ? 'Yes' : 'Not verified' ?></p>

                <p><strong>Ingredients:</strong> <?= $ingredients ? e(implode(', ', $ingredients)) : 'Not available' ?></p>
                <ul>
                    <?php foreach ($prices as $row): ?>
                        <li><?= e($row['storename']) ?>: $<?= e($row['price']) ?> (updated <?= e($row['lastupdated']) ?>)</li>
                    <?php endforeach; ?>
                </ul>

                <?php $flashHere = $listFlash && $listFlash['upc'] === $p['productupc']; ?>
                <?php if ($flashHere): ?>
                    <p class="<?= $listFlash['ok'] ? 'ok' : 'bad' ?>" role="status">
                        <?= e($listFlash['message']) ?> <a href="shopping_list.php">View lists</a>
                    </p>
                <?php endif; ?>

                <?php if (!$account): ?>
                    <p><a href="login.php">Log in</a> to add this to a grocery list.</p>
                <?php elseif (!$prices): ?>
                    <p>No <?= $storeIds ? 'selected ' : '' ?>store lists this product, so it can't be added to a list yet.</p>
                <?php else: ?>
                    <details class="add-list" <?= $flashHere && !$listFlash['ok'] ? 'open' : '' ?>>
                        <summary>Add to list</summary>
                        <form method="post" action="shopping_list.php">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                            <input type="hidden" name="action" value="add">
                            <input type="hidden" name="upc" value="<?= e($p['productupc']) ?>">
                            <input type="hidden" name="back" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">

                            <?php if ($myLists): ?>
                                <label>List
                                    <select name="list_id" class="list-choice">
                                        <?php foreach ($myLists as $l): ?>
                                            <option value="<?= e($l['shoppinglistid']) ?>"><?= e($l['listname']) ?></option>
                                        <?php endforeach; ?>
                                        <option value="0">+ Make a new list</option>
                                    </select>
                                </label>
                            <?php else: ?>
                                <input type="hidden" name="list_id" value="0">
                                <p>You don't have any lists yet. Name your first one.</p>
                            <?php endif; ?>

                            <label class="new-list">New list name
                                <input type="text" name="list_name" maxlength="255">
                            </label>

                            <label>Store
                                <select name="store_id">
                                    <?php foreach ($prices as $row): ?>
                                        <option value="<?= e($row['storeid']) ?>"><?= e($row['storename']) ?> ($<?= e($row['price']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </label>

                            <label>Quantity <input type="number" name="quantity" value="1" min="1" max="999" required></label>

                            <button type="submit">Add</button>
                        </form>
                    </details>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </main>

    <footer>
        <ul>
            <li><a href="footer/terms.php">Terms & Conditions</a></li>
            <li><a href="footer/privacy.php">Privacy Policy</a></li>
            <li><a href="footer/credits.php">Credits</a></li>
            <li><a href="footer/about.php">About</a></li>
        </ul>
        <p>Includes data &copy; <a href="https://world.openfoodfacts.org">Open Food Facts</a> contributors, available under the <a href="https://opendatacommons.org/licenses/odbl/1-0/">Open Database License</a>.</p>
    </footer>

    <script src="js/sidebar.js"></script>
    <script src="js/lists.js"></script>
</body>

</html>