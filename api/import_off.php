<?php
// Imports an Open Food Facts JSONL export into the eliac database. Command line only.
// Usage: php import_off.php <file.jsonl.gz> [how many to add] [country tag]

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/products_db.php';

$file = $argv[1] ?? '';
$limit = (int)($argv[2] ?? 1000);
$country = $argv[3] ?? 'en:united-states';

if (!is_file($file) || $limit < 1) {
    exit("Usage: php import_off.php <file.jsonl.gz> [how many to add] [country tag]\n");
}
if (!function_exists('gzopen')) {
    exit("Enable the zlib extension in php.ini.\n");
}

//Open Food Facts tag [name on the site, type, severity, ingredient keywords] (the last two only for new allergens)
//has en because open food facts is a language code that only recoginzes english tags
const ALLERGENS = [
    'en:gluten' => ['Gluten', 'Gluten', 5, 'wheat,barley,rye,oat,malt,gluten,semolina,spelt,durum,farina,couscous,bulgur,seitan,kamut,triticale'],
    'en:milk' => ['Dairy', 'Milk', 3, 'milk,butter,cream,cheese,whey,casein,lactose,yogurt,yoghurt,ghee,curd'],
    'en:eggs' => ['Eggs', 'Egg', 3, 'egg,albumin,mayonnaise,meringue'],
    'en:peanuts' => ['Peanuts', 'Nut', 3, 'peanut,groundnut'],
    'en:nuts' => ['Tree Nuts', 'Nut', 3, 'almond,cashew,walnut,pecan,hazelnut,pistachio,macadamia,brazil nut,pine nut,chestnut'],
    'en:soybeans' => ['Soy', 'Other', 3, 'soy,soya,soybean,tofu,edamame,miso,tempeh'],
    'en:fish' => ['Fish', 'Seafood', 3, 'fish,salmon,tuna,cod,anchovy,anchovies,sardine,haddock,tilapia'],
    'en:crustaceans' => ['Crustaceans', 'Seafood', 3, 'shrimp,prawn,crab,lobster,crayfish,krill'],
    'en:molluscs' => ['Molluscs', 'Seafood', 3, 'clam,oyster,mussel,squid,scallop,octopus,snail'],
    'en:sesame-seeds' => ['Sesame', 'Other', 3, 'sesame,tahini'],
    'en:celery' => ['Celery', 'Other', 3, 'celery,celeriac'],
    'en:mustard' => ['Mustard', 'Other', 3, 'mustard'],
    'en:lupin' => ['Lupin', 'Other', 3, 'lupin'],
    'en:sulphur-dioxide-and-sulphites' => ['Sulphites', 'Other', 3, 'sulphite,sulfite,sulphur dioxide,sulfur dioxide,metabisulphite,metabisulfite'],
];

function text($value)
{
    return is_string($value) ? trim($value) : '';
}

function tags($product, $key)
{
    return array_values(array_filter((array)($product[$key] ?? []), 'is_string'));
}

// First $length characters, without breaking UTF-8
function shorten($value, $length = 255)
{
    preg_match('/^.{0,' . $length . '}/us', $value, $m);
    return $m[0] ?? '';
}

//Splits on commas and semicolons, but not inside brackets
function split_ingredients($value)
{
    $parts = [];
    $current = '';
    $depth = 0;
    $length = strlen($value);
    for ($i = 0; $i < $length; $i++) {
        $ch = $value[$i];
        if (strpos('([{', $ch) !== false) {
            $depth++;
        } elseif (strpos(')]}', $ch) !== false) {
            $depth = max(0, $depth - 1);
        }
        // A comma between digits is a decimal, as in "0,5%"
        $decimal = $ch === ',' && $i > 0 && ctype_digit($value[$i - 1]) && ctype_digit($value[$i + 1] ?? '');
        if ($depth === 0 && ($ch === ',' || $ch === ';') && !$decimal) {
            $parts[] = $current;
            $current = '';
        } else {
            $current .= $ch;
        }
    }
    $parts[] = $current;
    return array_values(array_filter(array_map(fn($p) => trim($p, " \t\r\n._*"), $parts), 'strlen'));
}

function value(PDO $pdo, $sql, array $params)
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function run(PDO $pdo, $sql, array $params)
{
    $pdo->prepare($sql)->execute($params);
}

//Returns "added" or the reason the product was skipped.
function import_product(PDO $pdo, array $p, $country)
{
    if (!in_array($country, tags($p, 'countries_tags'), true)) {
        return 'other country';
    }

    $upc = text($p['code'] ?? '');
    $name = text($p['product_name_en'] ?? '') ?: text($p['product_name'] ?? '');
    $ingredientText = text($p['ingredients_text_en'] ?? '');
    if ($ingredientText === '' && ($p['lang'] ?? '') === 'en') {
        $ingredientText = text($p['ingredients_text'] ?? '');
    }

    //Without ingredients a product could wrongly look free of allergens
    if (!preg_match('/^\d{8,14}$/', $upc) || $name === '' || $ingredientText === '') {
        return 'Missing barcode, name or English ingredients';
    }

    $ingredients = split_ingredients(str_replace('_', '', $ingredientText));
    foreach ($ingredients as $i) {
        if (shorten($i) !== $i) {
            return 'Ingredient text too long to store safely';
        }
    }
    if (!$ingredients) {
        return 'Missing barcode, name or English ingredients';
    }

    // 1 = contains, 0 = may contain
    $found = [];
    foreach (['allergens_tags' => 1, 'traces_tags' => 0] as $key => $contains) {
        foreach (tags($p, $key) as $tag) {
            if ($tag === 'en:none') {
                continue;
            }
            if (!isset(ALLERGENS[$tag])) {
                return 'unrecognized allergen';
            }
            $found += [$tag => $contains];
        }
    }

    if (value($pdo, "SELECT 1 FROM product WHERE productupc = ?", [$upc]) !== false) {
        return 'already in database';
    }

    //Gluten-free only when the package is labeled so and no gluten is listed
    $glutenFree = in_array('en:no-gluten', tags($p, 'labels_tags'), true) && !isset($found['en:gluten']) ? 1 : 0;

    //Use the broadest English category so the sidebar stays short
    $category = 'Uncategorized';
    foreach (tags($p, 'categories_tags') as $tag) {
        if (strpos($tag, 'en:') === 0) {
            $category = shorten(ucwords(str_replace('-', ' ', substr($tag, 3))));
            break;
        }
    }

    $brand = shorten(trim(explode(',', text($p['brands'] ?? ''))[0])) ?: 'Unknown Brand';

    $pdo->beginTransaction();
    try {
        $categoryId = value($pdo, 
        "SELECT categoryid 
        FROM productcategory 
        WHERE categoryname = ? 
        AND parentcategoryid IS NULL", [$category]);
        if ($categoryId === false) {
            run($pdo, "INSERT INTO productcategory (categoryname, description) VALUES (?, ?)", [$category, 'Imported from Open Food Facts']);
            $categoryId = $pdo->lastInsertId();
        }

        $makerId = value($pdo, 
        "SELECT manufacturerid 
        FROM manufacturer 
        WHERE manufacturername = ?", [$brand]);
        if ($makerId === false) {
            //Open Food Facts has no phone numbers; the table requires one, so use zeros
            run($pdo, "INSERT INTO manufacturer (manufacturercontact, manufacturername) VALUES ('0000000000', ?)", [$brand]);
            $makerId = $pdo->lastInsertId();
        }

        run(
            $pdo,
            "INSERT INTO product (productupc, description, glutenfree, categoryid, manufacturerid) VALUES (?, ?, ?, ?, ?)",
            [$upc, shorten($name), $glutenFree, $categoryId, $makerId]
        );

        foreach ($ingredients as $i) {
            run($pdo, "INSERT IGNORE INTO ingredients (ingredient, productupc) VALUES (?, ?)", [$i, $upc]);
        }

        foreach ($found as $tag => $contains) {
            [$allergen, $type, $severity, $keywords] = ALLERGENS[$tag];
            if (value($pdo, "SELECT * FROM allergen WHERE allergenname = ?", [$allergen]) === false) {
                run($pdo, "INSERT INTO allergen (allergenname, allergentype, severitylevel, keywords) VALUES (?, ?, ?, ?)", [$allergen, $type, $severity, $keywords]);
            }
            run($pdo, "INSERT INTO allergenproduct (warninglabel, productupc, allergenname) VALUES (?, ?, ?)", [$contains, $upc, $allergen]);
        }

        $pdo->commit();
        return 'added';
    } catch (Exception $ex) {
        $pdo->rollBack();
        fwrite(STDERR, "$upc: {$ex->getMessage()}\n");
        return 'database error';
    }
}

$handle = gzopen($file, 'rb');
if (!$handle) {
    exit("Could not open the file.\n");
}

$counts = ['added' => 0];
$lines = 0;
//Reads one product at a time, so the file never has to be unzipped or held in memory
while ($counts['added'] < $limit && ($line = gzgets($handle)) !== false) {
    $lines++;
    $product = json_decode($line, true);
    $result = is_array($product) ? import_product($pdo, $product, $country) : 'unreadable line';
    $counts[$result] = ($counts[$result] ?? 0) + 1;

    if ($lines % 10000 === 0) {
        echo "Read $lines lines, added {$counts['added']}\n";
    }
}
gzclose($handle);

echo "\nDone. Read $lines lines.\n";
foreach ($counts as $reason => $n) {
    echo "  $reason: $n\n";
}