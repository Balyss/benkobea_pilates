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
    // Online fizetés. Üresen a weboldalon nem választható. sk_test_ vagy rk_test_ kezdetű (próba) kulccsal
    // csak a próbaoldalon működik, az élő oldalon nem.
    'stripe' => [
        'secret_key' => '',
    ],
    // Levelek a vendégeknek. Amíg a user vagy a password üres, nem megy ki levél.
    'mail' => [
        'user'     => '', // a küldő postafiók teljes email címe
        'password' => '', // a postafiók jelszava (Gmailnél 16 betűs alkalmazásjelszó)
        // Rackhostos postafiók: smtp.rackhost.hu. Gmail: smtp.gmail.com. A port mindkettőnél 465.
        'host'     => 'smtp.rackhost.hu',
        'port'     => 465,
        'reply_to' => '', // ide mennek a vendégek válaszai; üresen: a küldő címre
        'notify'   => '', // ide szól, ha egy vendég lemond; üresen: a küldő címre
        'site'     => 'https://enidombeaval.hu', // a levelekben lévő linkek eleje, almappa nélkül
    ],
];
