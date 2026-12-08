//Visit once to create the whole eliac database.
<?php

$host = "localhost";
$user = "root";
$pass = "";

$db   = "eliac";
$conn = new mysqli($host, $user, $pass);


if ($conn->connect_error) {
    die("Failed to connect to DB:" . $conn->connect_error);
}

$sql_db = "CREATE DATABASE IF NOT EXISTS $db
            DEFAULT CHARACTER SET utf8mb4
            COLLATE utf8mb4_unicode_ci";

if (!$conn->query($sql_db)) {
    die("Failed to create database" . $conn->error);
}

echo "<p>Database created/checked</p>";

$conn->select_db($db);
$queries = [];

$queries[] = "CREATE TABLE IF NOT EXISTS allergen (
    allergenname varchar(255) NOT NULL,
    allergentype varchar(255) NOT NULL,
    severitylevel integer NOT NULL,
    keywords varchar(500) NULL,
    PRIMARY KEY (allergenname),
    CONSTRAINT chk_severity CHECK (severitylevel BETWEEN 1 AND 5)
)";

$queries[] = "CREATE TABLE IF NOT EXISTS store (
    storeid integer NOT NULL AUTO_INCREMENT,
    storename varchar(255) NOT NULL,
    storeaddress varchar(255) NOT NULL,
    storephone varchar(16) NOT NULL,
    PRIMARY KEY (storeid),
    CONSTRAINT chk_store_phone CHECK (length(storephone) >= 10)
)";

$queries[] = "CREATE TABLE IF NOT EXISTS customer (
    customerid integer NOT NULL AUTO_INCREMENT,
    customerusername varchar(30)  NOT NULL,
    customeremail varchar(255) NOT NULL,
    password_hash varchar(255) NULL,
    role ENUM('user','store','admin') NOT NULL DEFAULT 'user',
    store_id integer NULL,
    failed_attempts integer NOT NULL DEFAULT 0,
    last_failed_at datetime NULL,
    rememberMe_hash varchar(255) NULL,
    rememberMe_expires datetime NULL,
    verify_token varchar(255) NULL,
    is_verified tinyint(1) NOT NULL DEFAULT 0,
    created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customerid),
    CONSTRAINT uq_customerusername UNIQUE (customerusername),
    CONSTRAINT uq_customeremail UNIQUE (customeremail),
    CONSTRAINT fk_customer_store FOREIGN KEY (store_id)
    REFERENCES store (storeid) ON DELETE CASCADE
)";

$queries[] = "CREATE TABLE IF NOT EXISTS manufacturer (
    manufacturerid integer NOT NULL AUTO_INCREMENT,
    manufacturercontact varchar(16)  NOT NULL,
    manufacturername varchar(255) NOT NULL,
    PRIMARY KEY (manufacturerid),
    CONSTRAINT chk_manufacturer_phone CHECK (length(manufacturercontact) >= 10)
)";

$queries[] = "CREATE TABLE IF NOT EXISTS productcategory (
    categoryid integer NOT NULL AUTO_INCREMENT,
    description varchar(255) NOT NULL,
    categoryname varchar(255) NOT NULL,
    parentcategoryid integer,
    PRIMARY KEY (categoryid),
    CONSTRAINT fk_productcategory_parent FOREIGN KEY (parentcategoryid)
        REFERENCES productcategory (categoryid) ON DELETE RESTRICT
)";

$queries[] = "CREATE TABLE IF NOT EXISTS product (
    productupc varchar(14)  NOT NULL,
    description varchar(255) NOT NULL,
    glutenfree boolean NOT NULL,
    categoryid integer NOT NULL,
    manufacturerid integer NOT NULL,
    PRIMARY KEY (productupc),
    CONSTRAINT fk_product_category FOREIGN KEY (categoryid)
        REFERENCES productcategory (categoryid) ON DELETE RESTRICT,
    CONSTRAINT fk_product_manufacturer FOREIGN KEY (manufacturerid)
        REFERENCES manufacturer (manufacturerid) ON DELETE RESTRICT
)";

$queries[] = "CREATE TABLE IF NOT EXISTS shoppinglist (
    shoppinglistid integer NOT NULL AUTO_INCREMENT,
    datecreated date NOT NULL,
    listname varchar(255) NOT NULL,
    customerid integer NOT NULL,
    PRIMARY KEY (shoppinglistid),
    CONSTRAINT fk_shoppinglist_customer FOREIGN KEY (customerid)
        REFERENCES customer (customerid) ON DELETE CASCADE
)";

$queries[] = "CREATE TABLE IF NOT EXISTS storeinventory (
    inventoryid integer NOT NULL AUTO_INCREMENT,
    price numeric(10,2) NOT NULL,
    lastupdated date NOT NULL,
    productupc varchar(14) NOT NULL,
    storeid integer NOT NULL,
    PRIMARY KEY (inventoryid),
    CONSTRAINT uq_storeinventory_product_store UNIQUE (productupc, storeid),
    CONSTRAINT chk_price CHECK (price >= 0),
    CONSTRAINT fk_storeinventory_product FOREIGN KEY (productupc)
        REFERENCES product (productupc) ON DELETE CASCADE,
    CONSTRAINT fk_storeinventory_store FOREIGN KEY (storeid)
        REFERENCES store (storeid) ON DELETE CASCADE
)";

$queries[] = "CREATE TABLE IF NOT EXISTS allergenproduct (
    warninglabel boolean NOT NULL,
    productupc varchar(14)  NOT NULL,
    allergenname varchar(255) NOT NULL,
    PRIMARY KEY (productupc, allergenname),
    CONSTRAINT fk_allergenproduct_product FOREIGN KEY (productupc)
        REFERENCES product (productupc) ON DELETE CASCADE,
    CONSTRAINT fk_allergenproduct_allergen FOREIGN KEY (allergenname)
        REFERENCES allergen (allergenname) ON DELETE RESTRICT
)";

$queries[] = "CREATE TABLE IF NOT EXISTS ingredients (
    ingredient varchar(255) NOT NULL,
    productupc varchar(14)  NOT NULL,
    PRIMARY KEY (productupc, ingredient),
    CONSTRAINT fk_ingredients_product FOREIGN KEY (productupc)
        REFERENCES product (productupc) ON DELETE CASCADE
)";

$queries[] = "CREATE TABLE IF NOT EXISTS shoppinglistitem (
    linenumber integer NOT NULL,
    shoppinglistid integer NOT NULL,
    productupc varchar(14) NOT NULL,
    quantity integer NOT NULL,
    storeid integer NOT NULL,
    PRIMARY KEY (shoppinglistid, linenumber),
    CONSTRAINT chk_quantity CHECK (quantity > 0),
    CONSTRAINT fk_shoppinglistitem_list FOREIGN KEY (shoppinglistid)
        REFERENCES shoppinglist (shoppinglistid) ON DELETE CASCADE,
    CONSTRAINT fk_shoppinglistitem_product FOREIGN KEY (productupc)
        REFERENCES product (productupc) ON DELETE RESTRICT,
    CONSTRAINT fk_shoppinglistitem_store FOREIGN KEY (storeid)
        REFERENCES store (storeid) ON DELETE RESTRICT
)";

foreach ($queries as $sql) {
    if (!$conn->query($sql)) {
        die("Query failed: " . $conn->error);
    }
}

echo "<p>Table created/checked</p>";

$conn->close();
