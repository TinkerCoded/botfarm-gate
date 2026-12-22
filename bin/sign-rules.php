<?php
/**
 * Sign rules/default.json after editing it:
 *
 *   php bin/sign-rules.php ~/.bfg-rules-signing.key
 *
 * Validates the JSON, then writes rules/default.json.sig. Commit both files.
 */

if ( PHP_SAPI !== 'cli' ) exit( 1 );
$key_path = $argv[1] ?? '';
$rules    = dirname( __DIR__ ) . '/rules/default.json';
if ( $key_path === '' || ! is_readable( $key_path ) ) {
    fwrite( STDERR, "Usage: php bin/sign-rules.php /path/to/secret.key\n" );
    exit( 1 );
}
$body = file_get_contents( $rules );
$set  = json_decode( $body, true );
if ( ! is_array( $set ) || empty( $set['rules'] ) || empty( $set['version'] ) ) {
    fwrite( STDERR, "rules/default.json is not valid (needs version and rules).\n" );
    exit( 1 );
}
$secret = base64_decode( trim( file_get_contents( $key_path ) ), true );
if ( false === $secret || strlen( $secret ) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES ) {
    fwrite( STDERR, "That is not a BotFarm Gate secret key.\n" );
    exit( 1 );
}
// Refuse to sign if the plugin's built-in public key doesn't belong to this
// secret key: every install would reject the signature.
$main = file_get_contents( dirname( __DIR__ ) . '/botfarm-gate.php' );
if ( ! preg_match( "/define\\( 'BFG_RULES_PUBKEY', '([^']*)' \\)/", $main, $m ) ) {
    fwrite( STDERR, "Could not find BFG_RULES_PUBKEY in botfarm-gate.php.\n" );
    exit( 1 );
}
$derived = base64_encode( sodium_crypto_sign_publickey_from_secretkey( $secret ) );
if ( ! hash_equals( $derived, $m[1] ) ) {
    fwrite( STDERR, "MISMATCH: botfarm-gate.php has BFG_RULES_PUBKEY\n  {$m[1]}\nbut this secret key's public key is\n  $derived\nNothing was signed.\n" );
    exit( 1 );
}
file_put_contents( $rules . '.sig', base64_encode( sodium_crypto_sign_detached( $body, $secret ) ) . "\n" );
echo "Signed rule set {$set['version']} (" . count( $set['rules'] ) . " rules) -> rules/default.json.sig\n";
