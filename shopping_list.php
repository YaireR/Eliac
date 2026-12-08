<?php
require __DIR__.'/includes/config.php';
require __DIR__ . "/auth.php";

$account = current_account($pdo);
if (!$account) {
    header("Location: login.php");
    exit;
}
$customerId = (int)$account['customerid'];

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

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
function run(PDO $pdo, $sql, array $params)
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
//Quanity Field per item
function quantity_field()
{
    $quantity = field('quantity');
    check(preg_match('/^[1-9]\d{0,2}$/', $quantity), "Quantity must be a whole number from 1 to 999.");
    return (int)$quantity;
}
//Returns the list name only if the list belongs to this customer. Locks the row until commit.
function own_list(PDO $pdo, $listId, $customerId)
{
    $name = run(
        $pdo,
        "SELECT listname FROM shoppinglist WHERE shoppinglistid = ? AND customerid = ? FOR UPDATE",
        [$listId, $customerId]
    )->fetchColumn();
    check($name !== false, "List not found.");
    return $name;
}
function create_list(PDO $pdo, $name, $customerId)
{
    check(preg_match('/^.{1,255}$/u', $name), "Enter a name for the new list.");
    $taken = run(
        $pdo,
        "SELECT *
        FROM shoppinglist
        WHERE customerid = ?
        AND listname = ?",
        [$customerId, $name]
    )->fetchColumn();
    check($taken === false, "You already have a list with that name.");
    run(
        $pdo,
        "INSERT INTO shoppinglist (datecreated, listname, customerid) VALUES (?, ?, ?)",
        [date('Y-m-d'), $name, $customerId]
    );
    return (int)$pdo->lastInsertId();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = field('action');
    $ok = true;
    try {
        check(hash_equals($_SESSION['csrf'], field('csrf')), "Your form expired. Please try again.");
        $pdo->beginTransaction();

        switch ($action) {
            case 'add':
                $upc = field('upc');
                $storeId = (int)field('store_id');
                $quantity = quantity_field();
                $stocked = run(
                    $pdo,
                    "SELECT * 
                    FROM storeinventory 
                    WHERE productupc = ? 
                    AND storeid = ?",
                    [$upc, $storeId]
                )->fetchColumn();
                check($stocked !== false, "That store does not carry this product.");

                $listId = (int)field('list_id');
                if ($listId === 0) {
                    $listName = field('list_name');
                    $listId = create_list($pdo, $listName, $customerId);
                } else {
                    $listName = own_list($pdo, $listId, $customerId);
                }

                $item = run(
                    $pdo,
                    "SELECT linenumber, quantity FROM shoppinglistitem
                     WHERE shoppinglistid = ? AND productupc = ? AND storeid = ?",
                    [$listId, $upc, $storeId]
                )->fetch();
                //prevent users from having more than 999 quanity 
                if ($item) {
                    $total = $item['quantity'] + $quantity;
                    check($total <= 999, "A list can hold at most 999 of one item.");
                    run(
                        $pdo,
                        "UPDATE shoppinglistitem SET quantity = ? WHERE shoppinglistid = ? AND linenumber = ?",
                        [$total, $listId, $item['linenumber']]
                    );
                    $done = "Already on \"$listName\". Quantity is now $total.";
                } else {
                    $line = (int)run(
                        $pdo,
                        "SELECT COALESCE(MAX(linenumber), 0) + 1 FROM shoppinglistitem WHERE shoppinglistid = ?",
                        [$listId]
                    )->fetchColumn();
                    run(
                        $pdo,
                        "INSERT INTO shoppinglistitem (linenumber, shoppinglistid, productupc, quantity, storeid)
                         VALUES (?, ?, ?, ?, ?)",
                        [$line, $listId, $upc, $quantity, $storeId]
                    );
                    $done = "Added to \"$listName\".";
                }
                break;
                //Return the fact that it is created
            case 'create':
                create_list($pdo, field('list_name'), $customerId);
                $done = "List created.";
                break;
                //Return the fact that the list is deleted
            case 'delete_list':
                $listId = (int)field('list_id');
                own_list($pdo, $listId, $customerId);
                run($pdo, "DELETE FROM shoppinglist WHERE shoppinglistid = ?", [$listId]);
                $done = "List deleted.";
                break;
                //Return that the quanity is now updated
            case 'quantity':
                $listId = (int)field('list_id');
                own_list($pdo, $listId, $customerId);
                run(
                    $pdo,
                    "UPDATE shoppinglistitem SET quantity = ? WHERE shoppinglistid = ? AND linenumber = ?",
                    [quantity_field(), $listId, (int)field('line')]
                );
                $done = "Quantity updated.";
                break;
                //Return that the item was removed
            case 'remove_item':
                $listId = (int)field('list_id');
                own_list($pdo, $listId, $customerId);
                run(
                    $pdo,
                    "DELETE FROM shoppinglistitem WHERE shoppinglistid = ? AND linenumber = ?",
                    [$listId, (int)field('line')]
                );
                $done = "Item removed.";
                break;

            default:
                check(false, "Unknown action.");
        }

        $pdo->commit();
    } catch (Exception $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $ok = false;
        if ($ex instanceof InvalidArgumentException) {
            $done = $ex->getMessage();
        } else {
            error_log($ex->getMessage());
            $done = "Something went wrong. Nothing was changed.";
        }
    }

    $_SESSION['list_flash'] = ['ok' => $ok, 'message' => $done, 'upc' => field('upc')];

    if ($action === 'add') {
        //Go back to the same search results, at the same product.
        parse_str(field('back'), $back);
        $anchor = preg_replace('/\D/', '', field('upc'));
        header("Location: dashboard.php?" . http_build_query($back) . "#p-" . $anchor);
    } else {
        header("Location: shopping_list.php");
    }
    exit;
}

$flash = $_SESSION['list_flash'] ?? null;
unset($_SESSION['list_flash']);

$lists = run(
    $pdo,
    "SELECT shoppinglistid, listname, datecreated FROM shoppinglist
     WHERE customerid = ? ORDER BY listname",
    [$customerId]
)->fetchAll();

$itemStmt = $pdo->prepare(
    "SELECT i.linenumber, i.quantity, p.description, s.storename, si.price
     FROM shoppinglistitem i
     JOIN product p ON p.productupc = i.productupc
     JOIN store s ON s.storeid = i.storeid
     LEFT JOIN storeinventory si ON si.productupc = i.productupc AND si.storeid = i.storeid
     WHERE i.shoppinglistid = ?
     ORDER BY s.storename, p.description"
);

function form_start($action, $listId = null, $line = null)
{
    echo '<form method="post" action="shopping_list.php">'
        . '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
        . '<input type="hidden" name="action" value="' . e($action) . '">';
    if ($listId !== null) {
        echo '<input type="hidden" name="list_id" value="' . e($listId) . '">';
    }
    if ($line !== null) {
        echo '<input type="hidden" name="line" value="' . e($line) . '">';
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Lists - Eliac</title>
    <link rel="stylesheet" href="css/header.css">
    <link rel="stylesheet" href="css/footer.css">
    <link rel="stylesheet" href="css/shopping_list.css">
</head>

<body>
    <?php require __DIR__ . '/header.php'; ?>
    <hr>

    <main class="manage">
        <h2>My Grocery Lists</h2>

        <?php if ($flash): ?>
            <p class="<?= $flash['ok'] ? 'ok' : 'bad' ?>"><?= e($flash['message']) ?></p>
        <?php endif; ?>

        <section id ="makeList">
            <h3>Make a new list</h3>
            <?php form_start('create'); ?>
            <label>List name <input type="text" name="list_name" maxlength="255" required></label>
            <button type="submit">Create list</button>
            </form>
            <p><a href="/eliac/dashboard.php">Search for products to add</a></p>
        </section>

        <!--If there are no lists -->
        <?php if (!$lists): ?>
            <p class="ok">You don't have any lists yet.</p>
        <?php endif; ?>

        <?php foreach ($lists as $list): ?>
            <?php
            $itemStmt->execute([$list['shoppinglistid']]);
            $items = $itemStmt->fetchAll();
            $cents = 0;
            $missing = false;
            ?>
            <section>
                <h3><?= e($list['listname']) ?></h3>
                <p>Created <?= e($list['datecreated']) ?></p>

                <?php foreach ($items as $item): ?>
                    <?php
                    if ($item['price'] === null) {
                        $missing = true;
                    } else {
                        $cents += (int)round($item['price'] * 100) * $item['quantity'];
                    }
                    ?>

                    <div class="row">
                        <span>
                            <?= e($item['description']) ?><br>
                            <small><?= e($item['storename']) ?>:
                                <?= $item['price'] === null ? 'no longer listed' : '$' . e(number_format((float)$item['price'], 2)) . ' each' ?></small>
                        </span>
                        <?php form_start('quantity', $list['shoppinglistid'], $item['linenumber']); ?>
                        <input type="number" name="quantity" min="1" max="999" value="<?= e($item['quantity']) ?>" aria-label="Quantity" required>
                        <button type="submit">Update</button>
                        </form>
                        <?php form_start('remove_item', $list['shoppinglistid'], $item['linenumber']); ?>
                        <button type="submit" class="danger">Remove</button>
                        </form>
                    </div>
                <?php endforeach; ?>

                <?php if ($items): ?>
                    <p><strong>Estimated total without tax: $<?= number_format($cents / 100, 2) ?></strong><?= $missing ? ' (not counting items without a price)' : '' ?></p>
                    <p>Always check the package label before buying.</p>
                <?php else: ?>
                    <p>This list is empty.</p>
                <?php endif; ?>

                <?php form_start('delete_list', $list['shoppinglistid']); ?>
                <button type="submit" class="danger" onclick="return confirm('Delete this whole list?')">Delete list</button>
                </form>
            </section>
        <?php endforeach; ?>
    </main>

    <footer>
        <ul>
            <li><a href="footer/terms.php">Terms & Conditions</a></li>
            <li><a href="footer/privacy.php">Privacy Policy</a></li>
            <li><a href="footer/credits.php">Credits</a></li>
            <li><a href="footer/about.php">About</a></li>
        </ul>
        <p>Includes data &copy;<a href="https://world.openfoodfacts.org">Open Food Facts</a> contributors, available under the <a href="https://opendatacommons.org/licenses/odbl/1-0/">Open Database License</a>.</p>
    </footer>
</body>

</html>