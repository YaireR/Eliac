<?php

const password_return = "8 characters, with a lowercase letter, an uppercase letter, a number and a special character.";

function password_rules($password)
{
    if (!is_string($password) || !mb_check_encoding($password, 'UTF-8')) {
        return "That password contains characters that are not allowed.";
    }
    if (mb_strlen($password, 'UTF-8') < 8) {
        return "Password must be at least 8 characters long.";
    }
    //Can't be longer than 30 bytes
    if (strlen($password) > 40) {
        return "Password can be at most 40 bytes long.";
    }

    $missing = [];
    //Has to contain a lowercase letter
    if (!preg_match('/\p{Ll}/u', $password)) {
        $missing[] = "a lowercase letter";
    }
    //Has to contain an uppercase letter
    if (!preg_match('/\p{Lu}/u', $password)) {
        $missing[] = "an uppercase letter";
    }
    //Has to contain a number
    if (!preg_match('/\p{Nd}/u', $password)) {
        $missing[] = "a number";
    }
    //Has to contain a special charchter
    if (!preg_match('/[^\p{L}\p{N}\s]/u', $password)) {
        $missing[] = "a special character";
    }

    if ($missing) {
        return "Password must also include " . implode(", ", $missing) . ".";
    }
    return null;
}