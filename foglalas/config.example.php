<?php
// Másold config.php néven ugyanebbe a mappába, és kézzel (FTP-n) töltsd fel.
// A config.php nem kerülhet a repóba, ezt a .gitignore is kizárja.
return [
    'dsn'      => 'mysql:host=mysql.rackhost.hu;dbname=ADATBAZIS;charset=utf8mb4',
    'user'     => 'FELHASZNALO',
    'password' => 'JELSZO',
    'cancel_hours' => 24, // az ÁSZF 5. pontja szerint
    'max_seats'    => 3,  // az űrlap szerint
    // Az oktatói oldal jelszava, legalább 12 karakter. Ne egyezzen az adatbáziséval.
    'admin_password' => '',
];
