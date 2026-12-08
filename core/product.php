<?php

class Product
{

    private $pdo;

    //Open Food Facts tag => [name on the site, type, severity, ingredient keywords] (the last two only for new allergens)
    const ALLERGENS = [
        'en:gluten' => ['Gluten', 'Gluten', 5, 'wheat,barley,rye,oat,malt,gluten,semolina,spelt,durum,farina,couscous,bulgur,seitan,kamut,triticale'],
        'en:milk' => ['Milk', 'Dairy', 3, 'milk,butter,cream,cheese,whey,casein,lactose,yogurt,yoghurt,ghee,curd'],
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

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // ---------- reading ----------

    public function read($q = '', $limit = 20, $offset = 0)
    {
        $sql = "SELECT p.productupc, p.description, p.glutenfree, c.categoryname, m.manufacturername
                FROM product p
                JOIN productcategory c ON c.categoryid = p.categoryid
                JOIN manufacturer m ON m.manufacturerid = p.manufacturerid";
        $params = [];
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $sql .= " WHERE p.description LIKE ? OR m.manufacturername LIKE ? OR p.productupc = ?";
            $params = [$like, $like, $q];
        }
        $sql .= " ORDER BY p.description LIMIT ? OFFSET ?";
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $i => $value) {
            $stmt->bindValue($i + 1, $value, PDO::PARAM_STR);
        }
        $stmt->bindValue(count($params) + 1, (int)$limit, PDO::PARAM_INT);
        $stmt->bindValue(count($params) + 2, (int)$offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function read_single($upc)
    {
        $stmt = $this->pdo->prepare(
            "SELECT p.productupc, p.description, p.glutenfree, c.categoryname, m.manufacturername
             FROM product p
             JOIN productcategory c ON c.categoryid = p.categoryid
             JOIN manufacturer m ON m.manufacturerid = p.manufacturerid
             WHERE p.productupc = ? LIMIT 1"
        );
        $stmt->execute([$upc]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        $stmt = $this->pdo->prepare("SELECT allergenname, warninglabel FROM allergenproduct WHERE productupc = ? ORDER BY allergenname");
        $stmt->execute([$upc]);
        $row['allergens'] = [];
        $row['may_contain'] = [];
        foreach ($stmt->fetchAll() as $a) {
            $row[$a['warninglabel'] ? 'allergens' : 'may_contain'][] = $a['allergenname'];
        }

        $stmt = $this->pdo->prepare("SELECT ingredient FROM ingredients WHERE productupc = ? ORDER BY ingredient");
        $stmt->execute([$upc]);
        $row['ingredients'] = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $stmt = $this->pdo->prepare(
            "SELECT s.storename, si.price, si.lastupdated FROM storeinventory si
             JOIN store s ON s.storeid = si.storeid WHERE si.productupc = ? ORDER BY si.price"
        );
        $stmt->execute([$upc]);
        $row['prices'] = $stmt->fetchAll();
        return $row;
    }

    // ---------- creating (Open Food Facts) ----------

    // Adds one Open Food Facts product. Returns "added" or the reason it was skipped.
    // $country is optional, such as "en:united-states"; products from elsewhere are skipped.
    public function create($p, $code, $country = '')
    {
        if (!is_array($p)) {
            return 'unreadable item';
        }
        if ($country !== '' && !in_array($country, self::tags($p, 'countries_tags'), true)) {
            return 'other country';
        }

        $upc = self::text($code !== '' ? $code : ($p['code'] ?? ''));
        $name = self::text($p['product_name_en'] ?? '') ?: self::text($p['product_name'] ?? '');
        $ingredientText = self::text($p['ingredients_text_en'] ?? '');
        if ($ingredientText === '' && ($p['lang'] ?? '') === 'en') {
            $ingredientText = self::text($p['ingredients_text'] ?? '');
        }

        // Without ingredients a product could wrongly look free of allergens
        if (!preg_match('/^\d{8,14}$/', $upc) || $name === '' || $ingredientText === '') {
            return 'missing barcode, name or English ingredients';
        }

        $ingredients = self::split_ingredients(str_replace('_', '', $ingredientText));
        foreach ($ingredients as $i) {
            if (self::shorten($i) !== $i) {
                return 'ingredient text too long to store safely';
            }
        }
        if (!$ingredients) {
            return 'missing barcode, name or English ingredients';
        }

        // 1 = contains, 0 = may contain
        $found = [];
        foreach (['allergens_tags' => 1, 'traces_tags' => 0] as $key => $contains) {
            foreach (self::tags($p, $key) as $tag) {
                if ($tag === 'en:none') {
                    continue;
                }
                if (!isset(self::ALLERGENS[$tag])) {
                    return 'unrecognized allergen';
                }
                $found += [$tag => $contains];
            }
        }

        if ($this->value("SELECT 1 FROM product WHERE productupc = ?", [$upc]) !== false) {
            return 'already in database';
        }

        // Gluten-free only when the package is labeled so and no gluten is listed
        $glutenFree = in_array('en:no-gluten', self::tags($p, 'labels_tags'), true) && !isset($found['en:gluten']) ? 1 : 0;

        $category = 'Uncategorized';
        foreach (self::tags($p, 'categories_tags') as $tag) {
            if (strpos($tag, 'en:') === 0) {
                $category = self::shorten(ucwords(str_replace('-', ' ', substr($tag, 3))));
                break;
            }
        }
        $brand = self::shorten(trim(explode(',', self::text($p['brands'] ?? ''))[0])) ?: 'Unknown Brand';

        $this->pdo->beginTransaction();
        try {
            $categoryId = $this->value("SELECT categoryid FROM productcategory WHERE categoryname = ? AND parentcategoryid IS NULL", [$category]);
            if ($categoryId === false) {
                $this->run("INSERT INTO productcategory (categoryname, description) VALUES (?, ?)", [$category, 'Imported from Open Food Facts']);
                $categoryId = $this->pdo->lastInsertId();
            }

            $makerId = $this->value("SELECT manufacturerid FROM manufacturer WHERE manufacturername = ?", [$brand]);
            if ($makerId === false) {
                // Open Food Facts has no phone numbers; the table requires one, so use zeros
                $this->run("INSERT INTO manufacturer (manufacturercontact, manufacturername) VALUES ('0000000000', ?)", [$brand]);
                $makerId = $this->pdo->lastInsertId();
            }

            $this->run(
                "INSERT INTO product (productupc, description, glutenfree, categoryid, manufacturerid) VALUES (?, ?, ?, ?, ?)",
                [$upc, self::shorten($name), $glutenFree, $categoryId, $makerId]
            );

            foreach ($ingredients as $i) {
                $this->run("INSERT IGNORE INTO ingredients (ingredient, productupc) VALUES (?, ?)", [$i, $upc]);
            }

            foreach ($found as $tag => $contains) {
                [$allergen, $type, $severity, $keywords] = self::ALLERGENS[$tag];
                if ($this->value("SELECT 1 FROM allergen WHERE allergenname = ?", [$allergen]) === false) {
                    $this->run("INSERT INTO allergen (allergenname, allergentype, severitylevel, keywords) VALUES (?, ?, ?, ?)", [$allergen, $type, $severity, $keywords]);
                }
                $this->run("INSERT INTO allergenproduct (warninglabel, productupc, allergenname) VALUES (?, ?, ?)", [$contains, $upc, $allergen]);
            }

            $this->pdo->commit();
            return 'added';
        } catch (Exception $ex) {
            $this->pdo->rollBack();
            error_log("$upc: " . $ex->getMessage());
            return 'database error';
        }
    }

    // ---------- helpers ----------

    private function value($sql, array $params)
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    private function run($sql, array $params)
    {
        $this->pdo->prepare($sql)->execute($params);
    }

    private static function text($value)
    {
        return is_string($value) || is_int($value) ? trim((string)$value) : '';
    }

    private static function tags($product, $key)
    {
        return array_values(array_filter((array)($product[$key] ?? []), 'is_string'));
    }

    // First $length characters, without breaking UTF-8
    private static function shorten($value, $length = 255)
    {
        preg_match('/^.{0,' . $length . '}/us', $value, $m);
        return $m[0] ?? '';
    }

    // Splits on commas and semicolons, but not inside brackets or decimals like "0,5%"
    private static function split_ingredients($value)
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
}

?>