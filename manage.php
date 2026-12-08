<?php
require __DIR__ . "/includes/config.php";
require __DIR__ . "/auth.php";
require __DIR__ . "/password_rules.php";

$account = current_account($pdo);
if (!$account) {
    header("Location: login.php");
    exit;
}
//Verify user is logged in and is either admin or store
$isAdmin = $account['role'] === 'admin';
$isStore = $account['role'] === 'store' && (int)$account['store_id'] > 0;
if (!$isAdmin && !$isStore) {
    http_response_code(403);
    exit("You do not have permission to view this page.");
}
$myStore = $isStore ? (int)$account['store_id'] : 0;

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
//Helper functions for database
function field($name)
{
    return isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
}
function check($ok, $message)
{
    if (!$ok) {
        throw new InvalidArgumentException($message);
    }
}
function exists(PDO $pdo, $sql, array $params)
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn() !== false;
}
function run(PDO $pdo, $sql, array $params)
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}
//First column of the first row, or false when there is none
function value(PDO $pdo, $sql, array $params)
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}
//Price has to have 1-6 digits and it can have two decimels
function price_field()
{
    $price = field('price');
    check(preg_match('/^\d{1,6}(\.\d{1,2})?$/', $price), "Enter a price such as 3.99.");
    return $price;
}
//A store account can only ever act on its own store.
function target_store(PDO $pdo, $isAdmin, $myStore)
{
    $id = $isAdmin ? (int)field('store_id') : $myStore;
    check(exists($pdo, "SELECT 1 FROM store WHERE storeid = ?", [$id]), "Choose a store.");
    return $id;
}
//Update an existing price of an item
function set_price(PDO $pdo, $upc, $storeId, $price)
{
    $today = date('Y-m-d');
    if (exists($pdo, "SELECT 1 FROM storeinventory WHERE productupc = ? AND storeid = ?", [$upc, $storeId])) {
        run(
            $pdo,
            "UPDATE storeinventory SET price = ?, lastupdated = ? WHERE productupc = ? AND storeid = ?",
            [$price, $today, $upc, $storeId]
        );
    } else {
        run(
            $pdo,
            "INSERT INTO storeinventory (price, lastupdated, productupc, storeid) VALUES (?, ?, ?, ?)",
            [$price, $today, $upc, $storeId]
        );
    }
}

//The Manage address, including any product searches in progress
function manage_url()
{
    $query = http_build_query(array_intersect_key($_GET, array_flip(['stock_q', 'unstock_q', 'delete_q', 'user_q', 'edit_user', 'category_q', 'edit_category'])));
    return 'manage.php' . ($query === '' ? '' : '?' . $query);
}
//Retrives the string from Get
function search_term($name)
{
    return isset($_GET[$name]) && is_string($_GET[$name]) ? trim($_GET[$name]) : '';
}
//Matches a product name, brand or exact UPC
//It can also do a search with the name being partially entered
function product_match($term)
{
    $like = '%' . addcslashes($term, '%_\\') . '%';
    return ["(p.description
     LIKE ? 
     OR m.manufacturername 
     LIKE ? 
     OR p.productupc = ?)", [$like, $like, $term]];
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        //Check if the random token that was generated is saved 
        check(hash_equals($_SESSION['csrf'], field('csrf')), "Your form expired. Please try again.");
        $action = field('action');
        //Allow only admin to do certian actions
        if (in_array($action, ['add_store', 'remove_store', 'add_login', 'delete_product', 'add_allergen', 'edit_user', 'delete_user'], true)) {
            check($isAdmin, "Only the admin can do that.");
        }
        $pdo->beginTransaction();

        switch ($action) {
            //Delete a user
            case 'delete_user':
                $id = (int)field('customerid');
                $adminPassword = isset($_POST['admin_password']) && is_string($_POST['admin_password']) ? $_POST['admin_password'] : '';

                check($adminPassword !== '', "Enter your admin password to delete a user.");
                $adminHash = (string)value($pdo, "SELECT password_hash FROM customer WHERE customerid = ?", [(int)$account['customerid']]);
                check(password_verify($adminPassword, $adminHash), "Your admin password is incorrect.");
                check($id !== (int)$account['customerid'], "You cannot delete your own account.");
                check(run($pdo, "DELETE FROM customer WHERE customerid = ?", [$id]) > 0, "User not found.");
                $done = "User deleted.";
                break;
            //Add exisiting catalog product to store inventory
            case 'stock':
                $upc = field('upc');
                check(exists($pdo, "SELECT * 
                FROM product 
                WHERE productupc = ?", [$upc]), "Choose a product.");
                set_price($pdo, $upc, target_store($pdo, $isAdmin, $myStore), price_field());
                $done = "Product saved to the store.";
                break;
            //Add a new product
            case 'new_product':
                $upc = field('upc');
                $name = field('description');
                $category = (int)field('category');
                $maker = (int)field('manufacturer');
                $ingredients = array_filter(array_map('trim', explode(',', field('ingredients'))), 'strlen');
                $unique = [];
                foreach ($ingredients as $i) {
                    $unique[strtolower($i)] = $i;
                }
                $chosen = array_unique(array_filter((array)($_POST['allergens'] ?? []), 'is_string'));
                $glutenFree = isset($_POST['glutenfree']) ? 1 : 0;
                //Do checks for each field
                check(preg_match('/^\d{8,14}$/', $upc), "The UPC must be 8 to 14 digits.");
                check(
                    !exists($pdo, "SELECT * 
                    FROM product 
                    WHERE productupc = ?", [$upc]),
                    "That UPC already exists. Use 'Add an existing product' instead."
                );
                check($name !== '' && strlen($name) <= 255, "Enter a product name.");
                check(exists($pdo, "SELECT * 
                FROM productcategory 
                WHERE categoryid = ?", [$category]), "Choose a category.");
                check($unique && max(array_map('strlen', $unique)) <= 255, "Enter the ingredients, separated by commas.");
                check(isset($_POST['confirmed']), "Confirm that you checked the ingredients and allergens against the label.");
                foreach ($chosen as $a) {
                    $stmt = $pdo->prepare("SELECT allergentype 
                    FROM allergen WHERE allergenname = ?");
                    $stmt->execute([$a]);
                    $type = $stmt->fetchColumn();
                    check($type !== false, "Unknown allergen.");
                    check(!($glutenFree && $type === 'Gluten'), "A product with a gluten allergen cannot be marked gluten-free.");
                }
                $storeId = target_store($pdo, $isAdmin, $myStore);
                $price = price_field();

                check(exists($pdo, "SELECT * 
                FROM manufacturer 
                WHERE manufacturerid = ?", [$maker]), "Choose a manufacturer.");

                run(
                    $pdo,
                    "INSERT INTO product (productupc, description, glutenfree, categoryid, manufacturerid) VALUES (?, ?, ?, ?, ?)",
                    [$upc, $name, $glutenFree, $category, $maker]
                );
                foreach ($unique as $i) {
                    run($pdo, "INSERT INTO ingredients (ingredient, productupc) VALUES (?, ?)", [$i, $upc]);
                }
                foreach ($chosen as $a) {
                    run($pdo, "INSERT INTO allergenproduct (warninglabel, productupc, allergenname) VALUES (1, ?, ?)", [$upc, $a]);
                }
                set_price($pdo, $upc, $storeId, $price);
                $done = "New product added.";
                break;
            //Add a manufacturer
            case 'add_manufacturer':
                $makerName = field('maker_name');
                $makerPhone = field('maker_phone');
                check(preg_match('/^.{1,255}$/u', $makerName), "Enter the manufacturer name.");
                check(preg_match('/^\d{10,16}$/', $makerPhone), "Enter the phone number as digits only, at least 10.");
                check(
                    !exists($pdo, "SELECT * 
                    FROM manufacturer 
                    WHERE manufacturername = ?", [$makerName]),
                    "That manufacturer already exists."
                );
                run(
                    $pdo,
                    "INSERT INTO manufacturer (manufacturercontact, manufacturername) VALUES (?, ?)",
                    [$makerPhone, $makerName]
                );
                $done = "Manufacturer added. You can now choose it when creating a product.";
                break;
            //Delete product from store inventory
            case 'unstock':
                $storeId = target_store($pdo, $isAdmin, $myStore);
                check(
                    run($pdo, "DELETE FROM storeinventory WHERE productupc = ? AND storeid = ?", [field('upc'), $storeId]) > 0,
                    "That product is not in this store."
                );
                $done = "Product removed from the store.";
                break;
            //Delete product 
            case 'delete_product':
                $upc = field('upc');
                // shopping list rows block deletion, so remove them first
                run($pdo, "DELETE FROM shoppinglistitem WHERE productupc = ?", [$upc]);
                check(run($pdo, "DELETE FROM product WHERE productupc = ?", [$upc]) > 0, "Product not found.");
                $done = "Product deleted.";
                break;
            //Add store
            case 'add_store':
                $name = field('storename');
                $address = field('storeaddress');
                $phone = field('storephone');
                check($name !== '' && $address !== '', "Enter the store name and address.");
                check(preg_match('/^\d{10,16}$/', $phone), "Enter the phone number as digits only, at least 10.");
                run($pdo, "INSERT INTO store (storename, storeaddress, storephone) VALUES (?, ?, ?)", [$name, $address, $phone]);
                $done = "Store added.";
                break;
            //Remove stores
            case 'remove_store':
                $id = (int)field('store_id');
                run($pdo, "DELETE FROM shoppinglistitem WHERE storeid = ?", [$id]);
                check(run($pdo, "DELETE FROM store WHERE storeid = ?", [$id]) > 0, "Store not found.");
                $done = "Store and its logins removed.";
                break;
            //add log in
            case 'add_login':
                $username = field('username');
                $email = field('email');
                $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
                check(preg_match('/^[A-Za-z0-9_]{3,30}$/', $username), "Usernames are 3 to 30 letters, numbers or underscores.");
                check(filter_var($email, FILTER_VALIDATE_EMAIL), "Enter a valid email.");
                $problem = password_rules($password);
                check($problem === null, (string)$problem);
                check(
                    !exists($pdo, "SELECT 1 FROM customer WHERE customerusername = ? OR customeremail = ?", [$username, $email]),
                    "That username or email is already used."
                );
                run(
                    $pdo,
                    "INSERT INTO customer (customerusername, customeremail, password_hash, role, store_id, is_verified) VALUES (?, ?, ?, 'store', ?, 1)",
                    [$username, $email, password_hash($password, PASSWORD_DEFAULT), target_store($pdo, $isAdmin, $myStore)]
                );
                $done = "Store login created.";
                break;
            //Add an allergen
            case 'add_allergen':
                $name = field('allergenname');
                $type = field('allergentype');
                $severity = field('severitylevel');
                $keywords = field('keywords');
                check(preg_match('/^.{1,255}$/u', $name), "Enter the allergen name.");
                check(preg_match('/^.{1,255}$/u', $type), "Enter the allergen type.");
                check(preg_match('/^[1-5]$/', $severity), "Choose a severity from 1 to 5.");
                check(preg_match('/^.{0,500}$/u', $keywords), "Keywords can be at most 500 characters.");
                check(!exists($pdo, "SELECT 1 FROM allergen WHERE allergenname = ?", [$name]), "That allergen already exists.");
                // The gluten-free check looks for the exact type "Gluten"
                if (strcasecmp($type, 'Gluten') === 0) {
                    $type = 'Gluten';
                }
                run(
                    $pdo,
                    "INSERT INTO allergen (allergenname, allergentype, severitylevel, keywords) VALUES (?, ?, ?, ?)",
                    [$name, $type, (int)$severity, $keywords === '' ? null : $keywords]
                );
                $done = "Allergen added.";
                break;
            //Add a category
            case 'add_category':
                $name = field('categoryname');
                $description = field('category_description');
                $parent = (int)field('parent');
                check(preg_match('/^.{1,255}$/u', $name), "Enter the category name.");
                check(preg_match('/^.{1,255}$/u', $description), "Enter a category description.");
                check(
                    $parent === 0 || exists($pdo, "SELECT 1 FROM productcategory WHERE categoryid = ?", [$parent]),
                    "Choose a valid parent category."
                );
                check(
                    !exists($pdo, "SELECT 1 FROM productcategory WHERE categoryname = ? AND COALESCE(parentcategoryid, 0) = CAST(? AS SIGNED)", [$name, $parent]),
                    "That category already exists there."
                );
                run(
                    $pdo,
                    "INSERT INTO productcategory (categoryname, description, parentcategoryid) VALUES (?, ?, ?)",
                    [$name, $description, $parent ?: null]
                );
                $done = $parent ? "Subcategory added." : "Category added.";
                break;
            //edit a category
            case 'edit_category':
                $id = (int)field('categoryid');
                $name = field('categoryname');
                $description = field('category_description');
                $parent = (int)field('parent');
                check(
                    value($pdo, "SELECT categoryid FROM productcategory WHERE categoryid = ? FOR UPDATE", [$id]) !== false,
                    "Category not found."
                );
                check(preg_match('/^.{1,255}$/u', $name), "Enter the category name.");
                check(preg_match('/^.{1,255}$/u', $description), "Enter a category description.");
                check(
                    $parent === 0 || exists($pdo, "SELECT 1 FROM productcategory WHERE categoryid = ?", [$parent]),
                    "Choose a valid parent category."
                );
                //Walk up from the new parent. Reaching this category would create a loop.
                $walk = $parent;
                $seen = [];
                while ($walk && !isset($seen[$walk])) {
                    check($walk !== $id, "A category cannot be placed inside itself or one of its own subcategories.");
                    $seen[$walk] = true;
                    $walk = (int)value($pdo, "SELECT parentcategoryid FROM productcategory WHERE categoryid = ?", [$walk]);
                }
                check(
                    !exists(
                        $pdo,
                        "SELECT * FROM productcategory WHERE categoryname = ? AND COALESCE(parentcategoryid, 0) = CAST(? AS SIGNED) AND categoryid <> ?",
                        [$name, $parent, $id]
                    ),
                    "That category already exists there."
                );
                run(
                    $pdo,
                    "UPDATE productcategory SET categoryname = ?, description = ?, parentcategoryid = ? WHERE categoryid = ?",
                    [$name, $description, $parent ?: null, $id]
                );
                $done = "Category updated.";
                break;
            //Edit a user
            case 'edit_user':
                $id = (int)field('customerid');
                $username = field('username');
                $email = field('email');
                $role = field('role');
                $storeFor = (int)field('user_store');
                $verified = isset($_POST['is_verified']) ? 1 : 0;
                $unlock = isset($_POST['unlock']);
                $adminPassword = isset($_POST['admin_password']) && is_string($_POST['admin_password']) ? $_POST['admin_password'] : '';

                check($adminPassword !== '', "Enter your admin password to save changes.");
                $adminHash = (string)value($pdo, "SELECT password_hash 
                FROM customer 
                WHERE customerid = ?", [(int)$account['customerid']]);
                check(password_verify($adminPassword, $adminHash), "Your admin password is incorrect.");

                $user = value($pdo, "SELECT customerid 
                FROM customer 
                WHERE customerid = ? 
                FOR UPDATE", [$id]);
                check($user !== false, "User not found.");
                check(preg_match('/^[A-Za-z0-9_]{3,30}$/', $username), "Usernames are 3 to 30 letters, numbers or underscores.");
                check(filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 255, "Enter a valid email.");
                check(in_array($role, ['user', 'store', 'admin'], true), "Choose a role.");
                check($id !== (int)$account['customerid'] || $role === 'admin', "You cannot remove your own admin role.");
                if ($role === 'store') {
                    check(exists($pdo, "SELECT * 
                    FROM store 
                    WHERE storeid = ?", [$storeFor]), "A store account needs a store.");
                }
                check(
                    !exists($pdo, "SELECT * 
                    FROM customer 
                    WHERE (customerusername = ? OR customeremail = ?) 
                    AND customerid <> ?", [$username, $email, $id]),
                    "That username or email is already used."
                );
                //The password hash is never touched here
                run(
                    $pdo,
                    "UPDATE customer SET customerusername = ?, customeremail = ?, role = ?, store_id = ?, is_verified = ?"
                        . ($unlock ? ", failed_attempts = 0, last_failed_at = NULL" : "") . " WHERE customerid = ?",
                    [$username, $email, $role, $role === 'store' ? $storeFor : null, $verified, $id]
                );
                $done = "User updated.";
                break;

            default:
                check(false, "Unknown action.");
        }

        $pdo->commit();
        //This will flash a message when a user commits a change, eg. store added 
        $_SESSION['flash'] = $done;
        header("Location: " . manage_url());
        exit;
    } catch (Exception $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($ex instanceof InvalidArgumentException) {
            $error = $ex->getMessage();
        } else {
            error_log($ex->getMessage());
            $error = "Something went wrong. Nothing was changed.";
        }
    }
}

$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

$stmt = $pdo->prepare("SELECT storeid, storename, storeaddress FROM store" . ($isStore ? " WHERE storeid = ?" : "") . " ORDER BY storename");
$stmt->execute($isStore ? [$myStore] : []);
$stores = $stmt->fetchAll();

$stockTerm = search_term('stock_q');
$unstockTerm = search_term('unstock_q');
$deleteTerm = search_term('delete_q');

function find_products(PDO $pdo, $term)
{
    if ($term === '') {
        return [];
    }
    [$where, $params] = product_match($term);
    $stmt = $pdo->prepare("SELECT p.productupc, p.description, m.manufacturername
        FROM product p
        JOIN manufacturer m ON m.manufacturerid = p.manufacturerid
        WHERE $where ORDER BY p.description LIMIT 50");
    $stmt->execute($params);
    return $stmt->fetchAll();
}
$stockResults = find_products($pdo, $stockTerm);
$deleteResults = $isAdmin ? find_products($pdo, $deleteTerm) : [];
$categories = $pdo->query("SELECT categoryid, categoryname, description, parentcategoryid FROM productcategory")->fetchAll();

//Label subcategories with their parents, such as "Bakery > Bread"
$byId = array_column($categories, null, 'categoryid');
foreach ($categories as &$c) {
    $label = $c['categoryname'];
    $parent = $c['parentcategoryid'];
    $seen = [];
    while ($parent && isset($byId[$parent]) && !isset($seen[$parent])) {
        $seen[$parent] = true;
        $label = $byId[$parent]['categoryname'] . ' > ' . $label;
        $parent = $byId[$parent]['parentcategoryid'];
    }
    $c['label'] = $label;
}
unset($c);
usort($categories, fn($a, $b) => strcasecmp($a['label'], $b['label']));

//The ids of a category and everything beneath it, which cannot be its new parent
function category_branch(array $categories, $id)
{
    $parents = array_column($categories, 'parentcategoryid', 'categoryid');
    $branch = [(int)$id => true];
    foreach ($parents as $child => $parent) {
        $walk = (int)$parent;
        $seen = [];
        while ($walk && !isset($seen[$walk])) {
            if ($walk === (int)$id) {
                $branch[(int)$child] = true;
                break;
            }
            $seen[$walk] = true;
            $walk = (int)($parents[$walk] ?? 0);
        }
    }
    return $branch;
}

$categoryTerm = search_term('category_q');
$categoryResults = [];
$editCategory = null;
if ($categoryTerm !== '') {
    foreach ($categories as $c) {
        if (mb_stripos($c['label'], $categoryTerm) !== false) {
            $categoryResults[] = $c;
            if (count($categoryResults) === 50) {
                break;
            }
        }
    }
}
$wantedCategory = (int)search_term('edit_category');
foreach ($categories as $c) {
    if ((int)$c['categoryid'] === $wantedCategory) {
        $editCategory = $c;
    }
}
// After a failed save, keep what was typed
if ($editCategory && $error && ($_POST['action'] ?? '') === 'edit_category') {
    $editCategory['categoryname'] = field('categoryname');
    $editCategory['description'] = field('category_description');
    $editCategory['parentcategoryid'] = (int)field('parent') ?: null;
}
$editCategoryBranch = $editCategory ? category_branch($categories, $editCategory['categoryid']) : [];

$userTerm = search_term('user_q');
$users = [];
$editUser = null;
if ($isAdmin && $userTerm !== '') {
    $like = '%' . addcslashes($userTerm, '%_\\') . '%';
    $stmt = $pdo->prepare("SELECT customerid, customerusername, customeremail, role, store_id, is_verified
        FROM customer WHERE customerusername LIKE ? OR customeremail LIKE ? ORDER BY customerusername LIMIT 50");
    $stmt->execute([$like, $like]);
    $users = $stmt->fetchAll();
    $wanted = (int)search_term('edit_user');
    foreach ($users as $u) {
        if ((int)$u['customerid'] === $wanted) {
            $editUser = $u;
        }
    }
    // After a failed save, keep what the admin typed
    if ($editUser && $error && ($_POST['action'] ?? '') === 'edit_user') {
        $editUser['customerusername'] = field('username');
        $editUser['customeremail'] = field('email');
        $editUser['role'] = field('role');
        $editUser['store_id'] = (int)field('user_store');
        $editUser['is_verified'] = isset($_POST['is_verified']) ? 1 : 0;
    }
}
$makers = $pdo->query("SELECT manufacturerid, manufacturername FROM manufacturer ORDER BY manufacturername")->fetchAll();
$allergens = $pdo->query("SELECT allergenname FROM allergen ORDER BY allergenname")->fetchAll();

$inventory = [];
if ($unstockTerm !== '') {
    [$where, $params] = product_match($unstockTerm);
    if ($isStore) {
        $where .= " AND si.storeid = ?";
        $params[] = $myStore;
    }
    $stmt = $pdo->prepare("SELECT si.productupc, si.storeid, si.price, p.description, s.storename
        FROM storeinventory si
        JOIN product p ON p.productupc = si.productupc
        JOIN manufacturer m ON m.manufacturerid = p.manufacturerid
        JOIN store s ON s.storeid = si.storeid
        WHERE $where ORDER BY p.description, s.storename LIMIT 50");
    $stmt->execute($params);
    $inventory = $stmt->fetchAll();
}

function form_start($action)
{
    echo '<form method="post" action="' . e(manage_url()) . '">'
        . '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
        . '<input type="hidden" name="action" value="' . e($action) . '">';
}
// A search box that reloads the page at the same card
function search_form($name, $term, $anchor, $label = 'Search by product name, brand or UPC')
{
    echo '<form method="get" action="manage.php#' . e($anchor) . '">'
        . '<label>' . e($label) . ' '
        . '<input type="search" name="' . e($name) . '" value="' . e($term) . '" required></label>'
        . '<button type="submit">Search</button></form>';
}
function search_note($term, array $results)
{
    if ($term === '') {
        return;
    }
    if (!$results) {
        echo '<p>No matches. Try a different search.</p>';
    } elseif (count($results) === 50) {
        echo '<p>Showing the first 50 matches. Search more specifically to narrow them.</p>';
    } else {
        echo '<p>' . count($results) . ' match(es).</p>';
    }
}
function store_picker(array $stores, $isAdmin)
{
    if (!$isAdmin) {
        return;
    }
    echo '<label>Store <span class="req" aria-hidden="true">*</span> <select name="store_id" required><option value="">Choose...</option>';
    foreach ($stores as $s) {
        echo '<option value="' . e($s['storeid']) . '">' . e($s['storename']) . '</option>';
    }
    echo '</select></label>';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage - Eliac</title>
    <link rel="stylesheet" href="css/header.css">
    <link rel="stylesheet" href="css/footer.css">
    <link rel="stylesheet" href="css/manage.css">
</head>

<body>
    <header>
        <h1><a href="dashboard.php">Eliac</a></h1>
        <nav>
            <ul>
                <li><a href="dashboard.php">Dashboard</a></li>
                <li><a href="logout.php">Sign Out</a></li>
            </ul>
        </nav>
    </header>
    <hr>

    <main class="manage two-col" data-open-action="<?= $error ? e($_POST['action'] ?? '') : '' ?>">
        <h2><?= $isAdmin ? 'Admin' : e($stores[0]['storename'] ?? 'Store') ?> management</h2>
        <?php if ($flash): ?><p class="ok"><?= e($flash) ?></p><?php endif; ?>
        <?php if ($error): ?><p class="bad"><?= e($error) ?></p><?php endif; ?>
        <p class="note"><span class="req">*</span> Required</p>

        <section id="stock">
            <h3>Add an existing product or change its price</h3>
            <?php search_form('stock_q', $stockTerm, 'stock'); ?>
            <?php search_note($stockTerm, $stockResults); ?>
            <?php if ($stockResults): ?>
                <?php form_start('stock'); ?>
                <label>Product <span class="req" aria-hidden="true">*</span>
                    <select name="upc" required>
                        <?php if (count($stockResults) > 1): ?>
                            <option value="">Choose...</option>
                        <?php endif; ?>
                        <?php foreach ($stockResults as $p): ?>
                            <option value="<?= e($p['productupc']) ?>"><?= e($p['description'] . ' - ' . $p['manufacturername'] . ' (' . $p['productupc'] . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php store_picker($stores, $isAdmin); ?>
                <label>Price <span class="req" aria-hidden="true">*</span> <input type="text" name="price" inputmode="decimal" required></label>
                <button type="submit">Save</button>
                </form>
            <?php endif; ?>
        </section>

        <section>
            <h3>Add a manufacturer</h3>
            <?php form_start('add_manufacturer'); ?>
            <label>Manufacturer name <span class="req" aria-hidden="true">*</span> <input type="text" name="maker_name" maxlength="255" required></label>
            <label>Phone (digits only) <span class="req" aria-hidden="true">*</span> <input type="tel" name="maker_phone" pattern="\d{10,16}" maxlength="16" required></label>
            <button type="submit">Add manufacturer</button>
            </form>
        </section>

        <section>
            <h3>Create a new product</h3>
            <?php form_start('new_product'); ?>
            <label>UPC <span class="req" aria-hidden="true">*</span> <input type="text" name="upc" inputmode="numeric" required></label>
            <label>Product name <span class="req" aria-hidden="true">*</span> <input type="text" name="description" required></label>
            <label>Category <span class="req" aria-hidden="true">*</span>
                <select name="category" required>
                    <option value="">Choose...</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= e($c['categoryid']) ?>"><?= e($c['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Manufacturer <span class="req" aria-hidden="true">*</span>
                <select name="manufacturer" required>
                    <option value="">Choose...</option>
                    <?php foreach ($makers as $m): ?>
                        <option value="<?= e($m['manufacturerid']) ?>"><?= e($m['manufacturername']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Ingredients (separate with commas) <span class="req" aria-hidden="true">*</span> <textarea name="ingredients" rows="3" required></textarea></label>
            <fieldset>
                <legend>Allergens</legend>
                <?php foreach ($allergens as $a): ?>
                    <label class="check"><input type="checkbox" name="allergens[]" value="<?= e($a['allergenname']) ?>"> <?= e($a['allergenname']) ?></label>
                <?php endforeach; ?>
            </fieldset>
            <label class="check"><input type="checkbox" name="glutenfree" value="1"> Gluten-free</label>
            <?php store_picker($stores, $isAdmin); ?>
            <label>Price <span class="req" aria-hidden="true">*</span> <input type="text" name="price" inputmode="decimal" required></label>
            <label class="check"><input type="checkbox" name="confirmed" value="1" required> I checked the ingredients and allergens against the label <span class="req" aria-hidden="true">*</span></label>
            <button type="submit">Create product</button>
            </form>
        </section>

        <section id="unstock">
            <h3>Remove a product from <?= $isAdmin ? 'a store' : 'your store' ?></h3>
            <?php search_form('unstock_q', $unstockTerm, 'unstock'); ?>
            <?php search_note($unstockTerm, $inventory); ?>
            <?php foreach ($inventory as $row): ?>
                <div class="row">
                    <span><?= e($row['description']) ?> ($<?= e($row['price']) ?>)<?= $isAdmin ? ' at ' . e($row['storename']) : '' ?></span>
                    <?php form_start('unstock'); ?>
                    <input type="hidden" name="upc" value="<?= e($row['productupc']) ?>">
                    <input type="hidden" name="store_id" value="<?= e($row['storeid']) ?>">
                    <button type="submit" class="danger">Remove</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </section>

        <section id="categories">
            <h3>Edit categories</h3>
            <p><small>Categories are shared, so changes show in every store.</small></p>
            <?php search_form('category_q', $categoryTerm, 'categories', 'Search by category name'); ?>
            <?php search_note($categoryTerm, $categoryResults); ?>
            <div class="scroll">
                <?php foreach ($categoryResults as $c): ?>
                    <div class="row">
                        <span><?= e($c['label']) ?></span>
                        <a class="button" href="<?= e('manage.php?' . http_build_query(['category_q' => $categoryTerm, 'edit_category' => $c['categoryid']]) . '#categories') ?>">Edit</a>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($editCategory): ?>
                <h4>Editing <?= e($editCategory['label']) ?></h4>
                <?php form_start('edit_category'); ?>
                <input type="hidden" name="categoryid" value="<?= e($editCategory['categoryid']) ?>">
                <label>Name <span class="req" aria-hidden="true">*</span> <input type="text" name="categoryname" maxlength="255" value="<?= e($editCategory['categoryname']) ?>" required></label>
                <label>Description <span class="req" aria-hidden="true">*</span> <input type="text" name="category_description" maxlength="255" value="<?= e($editCategory['description']) ?>" required></label>
                <label>Parent category (optional)
                    <select name="parent">
                        <option value="0">None (top-level category)</option>
                        <?php foreach ($categories as $c): ?>
                            <?php if (isset($editCategoryBranch[(int)$c['categoryid']])) {
                                continue;
                            } ?>
                            <option value="<?= e($c['categoryid']) ?>" <?= (int)$editCategory['parentcategoryid'] === (int)$c['categoryid'] ? 'selected' : '' ?>><?= e($c['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit">Save category</button>
                </form>
            <?php endif; ?>
        </section>

        <section>
            <h3>Add a category or subcategory</h3>
            <?php form_start('add_category'); ?>
            <label>Name <span class="req" aria-hidden="true">*</span> <input type="text" name="categoryname" maxlength="255" required></label>
            <label>Description <span class="req" aria-hidden="true">*</span> <input type="text" name="category_description" maxlength="255" required></label>
            <label>Parent category (optional)
                <select name="parent">
                    <option value="0">None (top-level category)</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= e($c['categoryid']) ?>"><?= e($c['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit">Add category</button>
            </form>
        </section>

        <!-- Only Admin can see this section -->
        <?php if ($isAdmin): ?>
            <section id="delete">
                <h3>Delete a product completely</h3>
                <?php search_form('delete_q', $deleteTerm, 'delete'); ?>
                <?php search_note($deleteTerm, $deleteResults); ?>
                <?php foreach ($deleteResults as $p): ?>
                    <div class="row">
                        <span><?= e($p['description']) ?><br><small><?= e($p['manufacturername']) ?>, UPC <?= e($p['productupc']) ?></small></span>
                        <?php form_start('delete_product'); ?>
                        <input type="hidden" name="upc" value="<?= e($p['productupc']) ?>">
                        <button type="submit" class="danger" onclick="return confirm('Delete this product from every store and shopping list?')">Delete</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </section>

            <section>
                <h3>Add a store</h3>
                <?php form_start('add_store'); ?>
                <label>Name <span class="req" aria-hidden="true">*</span> <input type="text" name="storename" maxlength="255" required></label>
                <label>Address <span class="req" aria-hidden="true">*</span> <input type="text" name="storeaddress" maxlength="255" required></label>
                <label>Phone (digits only) <span class="req" aria-hidden="true">*</span> <input type="tel" name="storephone" required></label>
                <button type="submit">Add store</button>
                </form>
            </section>

            <section>
                <h3>Create a store login</h3>
                <?php form_start('add_login'); ?>
                <p><small>Store must exist before adding store login <span class="req" aria-hidden="true">*</span></small></p>
                <?php store_picker($stores, true); ?>
                <label>Username <span class="req" aria-hidden="true">*</span> <input type="text" name="username" required autocomplete="off"></label>
                <label>Email <span class="req" aria-hidden="true">*</span> <input type="email" name="email" required autocomplete="off"></label>
                <label>Password <span class="req" aria-hidden="true">*</span> <input type="password" name="password" minlength="8" required autocomplete="new-password"></label>
                <p><small><?= e(password_return) ?></small></p>
                <button type="submit">Create login</button>
                </form>
            </section>

            <section>
                <h3>Remove a store</h3>
                <?php foreach ($stores as $s): ?>
                    <div class="row">
                        <span><?= e($s['storename']) ?>, <?= e($s['storeaddress']) ?></span>
                        <?php form_start('remove_store'); ?>
                        <input type="hidden" name="store_id" value="<?= e($s['storeid']) ?>">
                        <button type="submit" class="danger" onclick="return confirm('Remove this store, its prices, its logins and its shopping list items?')">Remove</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </section>

            <section>
                <h3>Add an allergen</h3>
                <?php form_start('add_allergen'); ?>
                <label>Allergen name <span class="req" aria-hidden="true">*</span> <input type="text" name="allergenname" maxlength="255" required></label>
                <label>Type <span class="req" aria-hidden="true">*</span> <input type="text" name="allergentype" maxlength="255" list="allergen-types" required></label>
                <datalist id="allergen-types">
                    <option value="Gluten"></option>
                    <option value="Dairy"></option>
                    <option value="Nut"></option>
                    <option value="Other"></option>
                </datalist>
                <label>Severity (1 low, 5 high) <span class="req" aria-hidden="true">*</span>
                    <select name="severitylevel" required>
                        <option value="">Choose...</option>
                        <?php for ($n = 1; $n <= 5; $n++): ?>
                            <option value="<?= $n ?>"><?= $n ?></option>
                        <?php endfor; ?>
                    </select>
                </label>
                <label>Keywords (optional) <input type="text" name="keywords" maxlength="500"></label>
                <button type="submit">Add allergen</button>
                </form>
            </section>

            <section id="users">
                <h3>Edit users</h3>
                <?php search_form('user_q', $userTerm, 'users', 'Search by username or email'); ?>
                <?php search_note($userTerm, $users); ?>
                <div class="scroll">
                    <?php foreach ($users as $u): ?>
                        <div class="row">
                            <span><?= e($u['customerusername']) ?> (<?= e($u['role']) ?>)<br><small><?= e($u['customeremail']) ?></small></span>
                            <a class="button" href="<?= e('manage.php?' . http_build_query(['user_q' => $userTerm, 'edit_user' => $u['customerid']]) . '#users') ?>">Edit</a>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($editUser): ?>
                    <h4>Editing <?= e($editUser['customerusername']) ?></h4>
                    <p>Passwords cannot be changed here.</p>
                    <?php form_start('edit_user'); ?>
                    <input type="hidden" name="customerid" value="<?= e($editUser['customerid']) ?>">
                    <label>Username <span class="req" aria-hidden="true">*</span> <input type="text" name="username" maxlength="30" value="<?= e($editUser['customerusername']) ?>" required></label>
                    <label>Email <span class="req" aria-hidden="true">*</span> <input type="email" name="email" maxlength="255" value="<?= e($editUser['customeremail']) ?>" required></label>
                    <label>Role <span class="req" aria-hidden="true">*</span>
                        <select name="role" required>
                            <?php foreach (['user', 'store', 'admin'] as $r): ?>
                                <option value="<?= $r ?>" <?= $editUser['role'] === $r ? 'selected' : '' ?>><?= $r ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Store (for store accounts)
                        <select name="user_store">
                            <option value="0">None</option>
                            <?php foreach ($stores as $s): ?>
                                <option value="<?= e($s['storeid']) ?>" <?= (int)$editUser['store_id'] === (int)$s['storeid'] ? 'selected' : '' ?>><?= e($s['storename']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="check"><input type="checkbox" name="is_verified" value="1" <?= $editUser['is_verified'] ? 'checked' : '' ?>> Email verified</label>
                    <label class="check"><input type="checkbox" name="unlock" value="1"> Unlock account (reset failed logins)</label>
                    <label>Your admin password <span class="req" aria-hidden="true">*</span> <input type="password" name="admin_password" autocomplete="current-password" required></label>
                    <button type="submit">Save user</button>
                    </form>
                    <?php if ((int)$editUser['customerid'] !== (int)$account['customerid']): ?>
                        <h4>Delete this user</h4>
                        <p><small>This also deletes their shopping lists. It cannot be undone.</small></p>
                        <?php form_start('delete_user'); ?>
                        <input type="hidden" name="customerid" value="<?= e($editUser['customerid']) ?>">
                        <label>Your admin password <span class="req" aria-hidden="true">*</span> <input type="password" name="admin_password" autocomplete="current-password" required></label>
                        <button type="submit" class="danger" onclick="return confirm('Permanently delete this user and their shopping lists?')">Delete user</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>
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

    <script src="js/manage.js"></script>
</body>

</html>