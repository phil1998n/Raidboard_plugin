<?php // A phone: "phone.php new NAME" prints its public values, "phone.php read" decrypts what arrived.
$dec = fn ($s) => base64_decode(strtr($s, '-_', '+/'));
$enc = fn ($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
@mkdir('/tmp/phones');
if ($argv[1] === 'new') {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);
    $ec = openssl_pkey_get_details($key)['ec'];
    $pub = "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    $phone = ['pem' => $pem, 'p256dh' => $enc($pub), 'auth' => $enc(random_bytes(16))];
    file_put_contents("/tmp/phones/$argv[2]", json_encode($phone));
    echo "p256dh={$phone['p256dh']}&auth={$phone['auth']}";
    exit;
}
foreach (glob('/tmp/push/*.json') as $file) {
    $m = json_decode(file_get_contents($file), true);
    $phone = json_decode(file_get_contents('/tmp/phones/' . basename($m['path'])), true);
    $b = base64_decode($m['body']);
    $as = substr($b, 21, 65);
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $as), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $ikm = hash_hkdf('sha256', openssl_pkey_derive($pem, $phone['pem']), 32, "WebPush: info\0" . $dec($phone['p256dh']) . $as, $dec($phone['auth']));
    $salt = substr($b, 0, 16);
    $plain = openssl_decrypt(substr($b, 86, -16), 'aes-128-gcm', hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt),
        OPENSSL_RAW_DATA, hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt), substr($b, -16));
    echo basename($m['path']), ' ', $m['urgency'], ' ', $plain === false ? 'BROKEN' : rtrim($plain, "\0\x02"), "\n";
}
