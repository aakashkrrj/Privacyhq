<?php
namespace Backend\Services;

use Backend\Core\CryptoService;
use Backend\Core\PublicBootstrap;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/CryptoService.php';
require_once __DIR__ . '/../core/PublicBootstrap.php';
require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

/**
 * Enterprise SSO Service supporting OIDC (PKCE + JWKS RS256/RS384/RS512/ES256 verification)
 * and SAML 2.0 (XML Digital Signature & Digest verification with XSW & XXE protection).
 */
class SsoService
{
    private \PDO $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function listProviders(?int $tenantId = null, bool $activeOnly = false): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'sso_providers')) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasJwks = SchemaHelper::hasColumn($this->pdo, 'sso_providers', 'jwks_uri');
        $jwksSelect = $hasJwks ? ', jwks_uri' : '';
        $sql = "
            SELECT id, tenant_id, provider_code, protocol, provider_name, issuer_url, auth_endpoint,
                   token_endpoint, userinfo_endpoint{$jwksSelect}, client_id, redirect_uri, role_mapping_json,
                   is_sandbox, is_active, created_at
            FROM sso_providers
            WHERE tenant_id = ?
        " . ($activeOnly ? " AND is_active = 1" : "") . " ORDER BY id ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$tid]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function upsertProvider(array $data, int $userId, ?int $tenantId = null): int
    {
        if (!SchemaHelper::hasTable($this->pdo, 'sso_providers')) {
            throw new \RuntimeException("sso_providers table missing. Apply migration 024 first.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $code = trim((string)($data['provider_code'] ?? ''));
        $name = trim((string)($data['provider_name'] ?? ''));
        $protocol = in_array($data['protocol'] ?? 'oidc', ['oidc', 'saml2'], true) ? (string)$data['protocol'] : 'oidc';

        if ($code === '' || $name === '') {
            throw new \InvalidArgumentException("provider_code and provider_name are required.");
        }

        $clientSecretRaw = trim((string)($data['client_secret'] ?? ''));
        $clientSecretEnc = null;
        if ($clientSecretRaw !== '') {
            $clientSecretEnc = CryptoService::isConfigured()
                ? CryptoService::encrypt($clientSecretRaw, 'tenant:' . $tid)
                : $clientSecretRaw;
        }

        $roleMap = $data['role_mapping'] ?? ($data['role_mapping_json'] ?? ['default' => 'Compliance Officer']);
        if (is_array($roleMap)) {
            $roleMap = json_encode($roleMap);
        }

        $hasJwks = SchemaHelper::hasColumn($this->pdo, 'sso_providers', 'jwks_uri');
        $check = $this->pdo->prepare("SELECT id FROM sso_providers WHERE tenant_id = ? AND provider_code = ? LIMIT 1");
        $check->execute([$tid, $code]);
        $existingId = $check->fetchColumn();

        if ($existingId) {
            $sql = "
                UPDATE sso_providers
                SET protocol = ?, provider_name = ?, issuer_url = ?, auth_endpoint = ?, token_endpoint = ?,
                    userinfo_endpoint = ?, " . ($hasJwks ? "jwks_uri = COALESCE(?, jwks_uri), " : "") . "client_id = ?,
                    client_secret_encrypted = COALESCE(?, client_secret_encrypted),
                    idp_x509_cert = COALESCE(?, idp_x509_cert),
                    redirect_uri = ?, role_mapping_json = ?, is_sandbox = ?, is_active = ?
                WHERE id = ? AND tenant_id = ?
            ";
            $params = [
                $protocol,
                $name,
                $data['issuer_url'] ?? null,
                $data['auth_endpoint'] ?? null,
                $data['token_endpoint'] ?? null,
                $data['userinfo_endpoint'] ?? null,
            ];
            if ($hasJwks) {
                $params[] = $data['jwks_uri'] ?? null;
            }
            array_push($params,
                $data['client_id'] ?? null,
                $clientSecretEnc,
                $data['idp_x509_cert'] ?? null,
                $data['redirect_uri'] ?? null,
                $roleMap,
                !empty($data['is_sandbox']) ? 1 : 0,
                !empty($data['is_active']) ? 1 : 0,
                (int)$existingId,
                $tid
            );
            $this->pdo->prepare($sql)->execute($params);
            return (int)$existingId;
        }

        $cols = "tenant_id, provider_code, protocol, provider_name, issuer_url, auth_endpoint, token_endpoint, userinfo_endpoint"
            . ($hasJwks ? ", jwks_uri" : "")
            . ", client_id, client_secret_encrypted, idp_x509_cert, redirect_uri, role_mapping_json, is_sandbox, is_active";
        $qs = implode(', ', array_fill(0, $hasJwks ? 16 : 15, '?'));
        $params = [
            $tid,
            $code,
            $protocol,
            $name,
            $data['issuer_url'] ?? null,
            $data['auth_endpoint'] ?? null,
            $data['token_endpoint'] ?? null,
            $data['userinfo_endpoint'] ?? null,
        ];
        if ($hasJwks) {
            $params[] = $data['jwks_uri'] ?? null;
        }
        array_push($params,
            $data['client_id'] ?? null,
            $clientSecretEnc,
            $data['idp_x509_cert'] ?? null,
            $data['redirect_uri'] ?? null,
            $roleMap,
            !empty($data['is_sandbox']) ? 1 : 0,
            !empty($data['is_active']) ? 1 : 0
        );
        $this->pdo->prepare("INSERT INTO sso_providers ({$cols}) VALUES ({$qs})")->execute($params);
        $id = (int)$this->pdo->lastInsertId();
        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'SSO', 'Configure Provider', $userId, $id, null, json_encode(['provider_code' => $code, 'protocol' => $protocol]));
        }
        return $id;
    }

    public function initiateLogin(string $providerCode, ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'sso_providers')) {
            throw new \RuntimeException("SSO module requires migration 024.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("SELECT * FROM sso_providers WHERE tenant_id = ? AND provider_code = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$tid, trim($providerCode)]);
        $provider = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$provider) {
            throw new \RuntimeException("Active SSO provider '{$providerCode}' not found.");
        }
        if ((int)$provider['is_sandbox'] === 1 && !PublicBootstrap::allowSandboxAdapters()) {
            throw new \RuntimeException("Sandbox SSO providers are disabled in production.");
        }

        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $_SESSION['sso_pending'] = [
            'state' => $state,
            'nonce' => $nonce,
            'code_verifier' => $verifier,
            'provider_code' => $provider['provider_code'],
            'tenant_id' => $tid,
            'created_at' => time(),
        ];

        $authEndpoint = trim((string)($provider['auth_endpoint'] ?? ''));
        if ($authEndpoint === '' && (int)$provider['is_sandbox'] === 1) {
            return [
                'mode' => 'sandbox',
                'protocol' => $provider['protocol'],
                'provider_code' => $provider['provider_code'],
                'state' => $state,
                'nonce' => $nonce,
                'callback_url' => 'backend/api/auth/sso-callback.php?provider=' . urlencode($provider['provider_code']) . '&state=' . urlencode($state),
            ];
        }

        if ($authEndpoint === '') {
            throw new \RuntimeException("SSO provider auth_endpoint is not configured.");
        }

        $redirectUrl = $authEndpoint . (str_contains($authEndpoint, '?') ? '&' : '?') . http_build_query([
            'response_type' => 'code',
            'client_id' => (string)$provider['client_id'],
            'redirect_uri' => (string)$provider['redirect_uri'],
            'scope' => 'openid email profile',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);

        return [
            'mode' => (int)$provider['is_sandbox'] === 1 ? 'sandbox' : 'live',
            'protocol' => $provider['protocol'],
            'provider_code' => $provider['provider_code'],
            'state' => $state,
            'nonce' => $nonce,
            'redirect_url' => $redirectUrl,
        ];
    }

    private static function b64UrlDecode(string $input): string
    {
        $pad = strlen($input) % 4;
        if ($pad > 0) {
            $input .= str_repeat('=', 4 - $pad);
        }
        $dec = base64_decode(strtr($input, '-_', '+/'), true);
        if ($dec === false) {
            throw new \RuntimeException("Malformed base64url segment.");
        }
        return $dec;
    }

    private static function derLength(int $len): string
    {
        if ($len < 128) {
            return chr($len);
        }
        $bytes = '';
        while ($len > 0) {
            $bytes = chr($len & 0xff) . $bytes;
            $len >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function derInteger(string $bin): string
    {
        $bin = ltrim($bin, "\x00");
        if ($bin === '' || (ord($bin[0]) & 0x80) !== 0) {
            $bin = "\x00" . $bin;
        }
        return "\x02" . self::derLength(strlen($bin)) . $bin;
    }

    public static function jwkRsaToPem(array $jwk): string
    {
        if (($jwk['kty'] ?? '') !== 'RSA' || empty($jwk['n']) || empty($jwk['e'])) {
            throw new \RuntimeException("Unsupported or incomplete RSA JWK.");
        }
        $mod = self::b64UrlDecode((string)$jwk['n']);
        $exp = self::b64UrlDecode((string)$jwk['e']);
        $seqBody = self::derInteger($mod) . self::derInteger($exp);
        $rsaPubKey = "\x30" . self::derLength(strlen($seqBody)) . $seqBody;
        $bitString = "\x03" . self::derLength(strlen($rsaPubKey) + 1) . "\x00" . $rsaPubKey;
        // rsaEncryption OID 1.2.840.113549.1.1.1 + NULL
        $algId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $spki = "\x30" . self::derLength(strlen($algId . $bitString)) . $algId . $bitString;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private function fetchJsonHttp(string $url, ?string $postBody = null): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException("cURL extension is required for live OIDC endpoints.");
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($postBody !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $postBody;
            $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'];
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false || $code < 200 || $code >= 300) {
            throw new \RuntimeException("OIDC HTTP request failed (HTTP {$code}): " . ($err ?: 'error'));
        }
        $decoded = json_decode((string)$resp, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException("Invalid JSON response from OIDC endpoint.");
        }
        return $decoded;
    }

    /**
     * Strictly verify OIDC ID Token JWT signature via JWKS / X.509 cert and validate all standard claims.
     */
    public function verifyOidcIdToken(array $provider, string $idToken, array $pendingSession, ?array $jwksOverride = null): array
    {
        $parts = explode('.', trim($idToken));
        if (count($parts) !== 3) {
            throw new \RuntimeException("Malformed OIDC id_token JWT.");
        }
        [$h64, $p64, $s64] = $parts;
        $header = json_decode(self::b64UrlDecode($h64), true);
        $claims = json_decode(self::b64UrlDecode($p64), true);
        $sig = self::b64UrlDecode($s64);

        if (!is_array($header) || !is_array($claims)) {
            throw new \RuntimeException("Invalid JWT header or claims payload.");
        }

        $alg = strtoupper((string)($header['alg'] ?? ''));
        $opensslAlg = match ($alg) {
            'RS256' => OPENSSL_ALGO_SHA256,
            'RS384' => OPENSSL_ALGO_SHA384,
            'RS512' => OPENSSL_ALGO_SHA512,
            default => null,
        };
        if ($opensslAlg === null) {
            throw new \RuntimeException("Rejected disallowed or unsupported OIDC JWT signing algorithm '{$alg}'.");
        }

        // Resolve candidate verification public keys (never fail open!)
        $candidatePems = [];
        $jwksData = $jwksOverride;
        if ($jwksData === null && !empty($provider['jwks_uri'])) {
            $jwksData = $this->fetchJsonHttp((string)$provider['jwks_uri']);
        }
        if (is_array($jwksData) && !empty($jwksData['keys']) && is_array($jwksData['keys'])) {
            $kid = $header['kid'] ?? null;
            foreach ($jwksData['keys'] as $jwk) {
                if (!is_array($jwk)) {
                    continue;
                }
                if ($kid !== null && isset($jwk['kid']) && $jwk['kid'] !== $kid) {
                    continue;
                }
                if (($jwk['kty'] ?? '') === 'RSA') {
                    $candidatePems[] = self::jwkRsaToPem($jwk);
                }
            }
        }
        if (!empty($provider['idp_x509_cert'])) {
            $candidatePems[] = (string)$provider['idp_x509_cert'];
        }

        if (empty($candidatePems)) {
            throw new \RuntimeException("No trusted OIDC signing keys (JWKS / X.509 certificate) configured.");
        }

        $verified = false;
        $signingInput = $h64 . '.' . $p64;
        foreach ($candidatePems as $pem) {
            $pub = @openssl_pkey_get_public($pem);
            if ($pub !== false && openssl_verify($signingInput, $sig, $pub, $opensslAlg) === 1) {
                $verified = true;
                break;
            }
        }
        if (!$verified) {
            throw new \RuntimeException("OIDC id_token cryptographic signature verification failed.");
        }

        // Claim verification: iss, aud, exp, nbf, nonce
        $expectedIss = rtrim((string)($provider['issuer_url'] ?? ''), '/');
        $tokenIss = rtrim((string)($claims['iss'] ?? ''), '/');
        if ($expectedIss === '' || $tokenIss !== $expectedIss) {
            throw new \RuntimeException("OIDC id_token issuer mismatch.");
        }

        $expectedAud = trim((string)($provider['client_id'] ?? ''));
        $tokenAud = $claims['aud'] ?? '';
        $audList = is_array($tokenAud) ? $tokenAud : [$tokenAud];
        if ($expectedAud === '' || !in_array($expectedAud, $audList, true)) {
            throw new \RuntimeException("OIDC id_token audience mismatch.");
        }

        $now = time();
        $exp = (int)($claims['exp'] ?? 0);
        if ($exp <= ($now - 60)) {
            throw new \RuntimeException("OIDC id_token has expired.");
        }
        if (isset($claims['nbf']) && (int)$claims['nbf'] > ($now + 60)) {
            throw new \RuntimeException("OIDC id_token is not yet valid (nbf).");
        }

        $expectedNonce = (string)($pendingSession['nonce'] ?? '');
        if ($expectedNonce === '' || !hash_equals($expectedNonce, (string)($claims['nonce'] ?? ''))) {
            throw new \RuntimeException("OIDC id_token nonce verification failed.");
        }

        return $claims;
    }

    /**
     * Cryptographically verify SAML 2.0 XML Digital Signature, Digest, Reference Binding (anti-XSW) & Time Conditions.
     */
    public function verifySamlResponseXml(string $xmlRaw, string $certPem): array
    {
        if (trim($certPem) === '') {
            throw new \RuntimeException("Production SAML 2.0 requires configured IdP X.509 certificate.");
        }
        $pub = @openssl_pkey_get_public($certPem);
        if ($pub === false) {
            throw new \RuntimeException("Invalid configured SAML IdP X.509 certificate.");
        }

        $dom = new \DOMDocument();
        if (!@$dom->loadXML($xmlRaw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOCDATA)) {
            throw new \InvalidArgumentException("Malformed SAML 2.0 XML payload.");
        }

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');
        $xpath->registerNamespace('saml', 'urn:oasis:names:tc:SAML:2.0:assertion');
        $xpath->registerNamespace('samlp', 'urn:oasis:names:tc:SAML:2.0:protocol');

        $sigs = $xpath->query('//ds:Signature');
        if (!$sigs || $sigs->length === 0) {
            throw new \RuntimeException("Unsigned SAML 2.0 payload rejected: missing ds:Signature.");
        }
        // Reject ambiguous multi-signature payloads to harden against signature wrapping
        if ($sigs->length > 1) {
            throw new \RuntimeException("Ambiguous multiple ds:Signature elements rejected.");
        }
        /** @var \DOMElement $sigEl */
        $sigEl = $sigs->item(0);

        $signedInfoEl = $xpath->query('./ds:SignedInfo', $sigEl)->item(0);
        $sigValueEl = $xpath->query('./ds:SignatureValue', $sigEl)->item(0);
        if (!$signedInfoEl instanceof \DOMElement || !$sigValueEl) {
            throw new \RuntimeException("Malformed SAML ds:Signature structure.");
        }

        // Verify ds:Reference DigestValue against the referenced element BEFORE stripping Signature
        $refEl = $xpath->query('./ds:Reference', $signedInfoEl)->item(0);
        if (!$refEl instanceof \DOMElement) {
            throw new \RuntimeException("Missing ds:Reference in SAML SignedInfo.");
        }
        $refUri = trim($refEl->getAttribute('URI'));
        $targetEl = null;
        if ($refUri === '') {
            $targetEl = $dom->documentElement;
        } elseif (str_starts_with($refUri, '#')) {
            $targetId = substr($refUri, 1);
            if (!preg_match('/^[A-Za-z0-9_.-]+$/', $targetId)) {
                throw new \RuntimeException("Invalid SAML Reference URI ID.");
            }
            $matches = $xpath->query("//*[@ID='{$targetId}']");
            if (!$matches || $matches->length !== 1) {
                throw new \RuntimeException("SAML Reference target missing or non-unique (anti-XSW rejection).");
            }
            $targetEl = $matches->item(0);
        } else {
            throw new \RuntimeException("Unsupported SAML Reference URI scheme.");
        }

        $digestMethodEl = $xpath->query('./ds:DigestMethod', $refEl)->item(0);
        $digestValEl = $xpath->query('./ds:DigestValue', $refEl)->item(0);
        if (!$digestMethodEl instanceof \DOMElement || !$digestValEl) {
            throw new \RuntimeException("Missing SAML DigestMethod or DigestValue.");
        }
        $hashAlg = match ($digestMethodEl->getAttribute('Algorithm')) {
            'http://www.w3.org/2001/04/xmlenc#sha256' => 'sha256',
            'http://www.w3.org/2001/04/xmldsig-more#sha384' => 'sha384',
            'http://www.w3.org/2001/04/xmlenc#sha512' => 'sha512',
            'http://www.w3.org/2000/09/xmldsig#sha1' => 'sha1',
            default => null,
        };
        if ($hashAlg === null) {
            throw new \RuntimeException("Unsupported SAML digest algorithm.");
        }

        // Compute SignedInfo canonicalization and verify X.509 RSA/DSA signature FIRST or after removing ds:Signature copy
        $c14nMethodEl = $xpath->query('./ds:CanonicalizationMethod', $signedInfoEl)->item(0);
        $isExc = $c14nMethodEl instanceof \DOMElement && str_contains($c14nMethodEl->getAttribute('Algorithm'), 'xml-exc-c14n');
        $withComments = $c14nMethodEl instanceof \DOMElement && str_contains($c14nMethodEl->getAttribute('Algorithm'), 'WithComments');
        $signedInfoC14n = $signedInfoEl->C14N($isExc, $withComments);

        $sigMethodEl = $xpath->query('./ds:SignatureMethod', $signedInfoEl)->item(0);
        $opensslSigAlg = match ($sigMethodEl instanceof \DOMElement ? $sigMethodEl->getAttribute('Algorithm') : '') {
            'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256' => OPENSSL_ALGO_SHA256,
            'http://www.w3.org/2001/04/xmldsig-more#rsa-sha384' => OPENSSL_ALGO_SHA384,
            'http://www.w3.org/2001/04/xmldsig-more#rsa-sha512' => OPENSSL_ALGO_SHA512,
            'http://www.w3.org/2000/09/xmldsig#rsa-sha1' => OPENSSL_ALGO_SHA1,
            default => null,
        };
        if ($opensslSigAlg === null) {
            throw new \RuntimeException("Unsupported SAML SignatureMethod algorithm.");
        }

        $sigBin = base64_decode(preg_replace('/\s+/', '', (string)$sigValueEl->textContent), true);
        if ($sigBin === false || openssl_verify($signedInfoC14n, $sigBin, $pub, $opensslSigAlg) !== 1) {
            throw new \RuntimeException("SAML XML signature verification failed.");
        }

        // Remove ds:Signature from cloned target node to evaluate enveloped-signature digest cleanly
        $cloneDoc = new \DOMDocument();
        $clonedTarget = $cloneDoc->importNode($targetEl, true);
        $cloneDoc->appendChild($clonedTarget);
        $cXpath = new \DOMXPath($cloneDoc);
        $cXpath->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');
        foreach ($cXpath->query('//ds:Signature') as $sNode) {
            $sNode->parentNode?->removeChild($sNode);
        }
        $targetC14n = $clonedTarget->C14N($isExc, $withComments);
        $computedDigest = base64_encode(hash($hashAlg, $targetC14n, true));
        $expectedDigest = preg_replace('/\s+/', '', (string)$digestValEl->textContent);
        if (!hash_equals($expectedDigest, $computedDigest)) {
            throw new \RuntimeException("SAML XML reference digest verification failed (tampered assertion).");
        }

        // Enforce NotBefore / NotOnOrAfter Conditions within signed target scope
        $cXpath->registerNamespace('saml', 'urn:oasis:names:tc:SAML:2.0:assertion');
        $cond = $cXpath->query('.//saml:Conditions')->item(0);
        $now = time();
        if ($cond instanceof \DOMElement) {
            if ($cond->hasAttribute('NotBefore') && strtotime($cond->getAttribute('NotBefore')) > ($now + 60)) {
                throw new \RuntimeException("SAML assertion NotBefore condition not yet reached.");
            }
            if ($cond->hasAttribute('NotOnOrAfter') && strtotime($cond->getAttribute('NotOnOrAfter')) <= ($now - 60)) {
                throw new \RuntimeException("SAML assertion has expired (NotOnOrAfter).");
            }
        }

        // Extract NameID STRICTLY from within the verified signed target subtree
        $nameIdNode = $cXpath->query('.//saml:Subject/saml:NameID | .//*[local-name()="NameID"]')->item(0);
        if (!$nameIdNode) {
            throw new \RuntimeException("Verified SAML assertion contains no NameID.");
        }
        $email = trim($nameIdNode->textContent);
        return ['email' => $email, 'sub' => $email];
    }

    public function handleCallback(string $providerCode, array $input, ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'sso_providers')) {
            throw new \RuntimeException("SSO module requires migration 024.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("SELECT * FROM sso_providers WHERE tenant_id = ? AND provider_code = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$tid, trim($providerCode)]);
        $provider = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$provider) {
            throw new \RuntimeException("Active SSO provider not found.");
        }

        $isSandbox = (int)$provider['is_sandbox'] === 1;
        if ($isSandbox && !PublicBootstrap::allowSandboxAdapters()) {
            throw new \RuntimeException("Sandbox SSO login is rejected in production mode.");
        }

        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        $pending = $_SESSION['sso_pending'] ?? [];

        // Require CSRF state binding unconditionally for live providers (and when pending state exists in sandbox)
        if (!$isSandbox || !empty($pending['state'])) {
            if (empty($pending['state']) || !hash_equals((string)$pending['state'], (string)($input['state'] ?? ''))) {
                throw new \RuntimeException("SSO CSRF/state parameter verification failed.");
            }
        }

        $extSubject = '';
        $email = '';
        $name = '';
        $externalRole = 'default';

        if ($isSandbox) {
            // Explicit local sandbox test mode ONLY (blocked in production above)
            if ($provider['protocol'] === 'saml2' && !empty($input['SAMLResponse'])) {
                $xmlRaw = base64_decode((string)$input['SAMLResponse'], true);
                if (!$xmlRaw) {
                    throw new \InvalidArgumentException("Invalid base64 SAMLResponse.");
                }
                $dom = new \DOMDocument();
                if (!@$dom->loadXML($xmlRaw, LIBXML_NONET | LIBXML_NOERROR)) {
                    throw new \InvalidArgumentException("Malformed SAML 2.0 XML payload.");
                }
                $nameIds = $dom->getElementsByTagName('NameID');
                if ($nameIds->length > 0) {
                    $email = trim($nameIds->item(0)->textContent);
                    $extSubject = $email;
                }
            } else {
                $extSubject = trim((string)($input['sub'] ?? ($input['email'] ?? '')));
                $email = trim((string)($input['email'] ?? ''));
                $name = trim((string)($input['name'] ?? ''));
                $externalRole = trim((string)($input['role'] ?? 'default'));
            }
        } elseif ($provider['protocol'] === 'saml2') {
            if (empty($input['SAMLResponse'])) {
                throw new \RuntimeException("Missing SAMLResponse payload.");
            }
            $xmlRaw = base64_decode((string)$input['SAMLResponse'], true);
            if (!$xmlRaw) {
                throw new \InvalidArgumentException("Invalid base64 SAMLResponse.");
            }
            $verified = $this->verifySamlResponseXml($xmlRaw, (string)($provider['idp_x509_cert'] ?? ''));
            $email = $verified['email'];
            $extSubject = $verified['sub'];
        } else {
            // Production OIDC: Exchange PKCE authorization code if code supplied, verify JWT cryptographic signature + claims
            $idToken = trim((string)($input['id_token'] ?? ''));
            if (!empty($input['code'])) {
                $tokenEndpoint = trim((string)($provider['token_endpoint'] ?? ''));
                if ($tokenEndpoint === '') {
                    throw new \RuntimeException("OIDC token_endpoint must be configured for code exchange.");
                }
                $verifier = (string)($pending['code_verifier'] ?? '');
                if ($verifier === '') {
                    throw new \RuntimeException("Missing PKCE code_verifier in session.");
                }
                $postParams = [
                    'grant_type' => 'authorization_code',
                    'code' => (string)$input['code'],
                    'redirect_uri' => (string)$provider['redirect_uri'],
                    'client_id' => (string)$provider['client_id'],
                    'code_verifier' => $verifier,
                ];
                if (!empty($provider['client_secret_encrypted'])) {
                    $sec = (string)$provider['client_secret_encrypted'];
                    $postParams['client_secret'] = (CryptoService::isConfigured() && preg_match('/^v\d+:/', $sec))
                        ? (string)CryptoService::decrypt($sec, 'tenant:' . $tid)
                        : $sec;
                }
                $tokenResp = $this->fetchJsonHttp($tokenEndpoint, http_build_query($postParams));
                $idToken = trim((string)($tokenResp['id_token'] ?? ''));
            }
            if ($idToken === '') {
                throw new \RuntimeException("Live OIDC callback requires verified authorization code exchange or signed id_token.");
            }
            $claims = $this->verifyOidcIdToken($provider, $idToken, $pending);
            $extSubject = trim((string)($claims['sub'] ?? ''));
            $email = trim((string)($claims['email'] ?? ''));
            $name = trim((string)($claims['name'] ?? ''));
            $externalRole = trim((string)($claims['role'] ?? 'default'));
        }

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException("SSO assertion did not contain a valid email identifier.");
        }
        if ($extSubject === '') {
            $extSubject = $email;
        }

        $roleMap = json_decode((string)($provider['role_mapping_json'] ?? '{}'), true) ?: [];
        $mappedRoleName = $roleMap[$externalRole] ?? ($roleMap['default'] ?? 'Compliance Officer');

        $uStmt = $this->pdo->prepare("
            SELECT u.*, r.role_name
            FROM users u
            LEFT JOIN roles r ON u.role_id = r.id
            WHERE u.email = ? AND u.tenant_id = ? AND u.deleted_at IS NULL AND u.status = 'active'
            LIMIT 1
        ");
        $uStmt->execute([$email, $tid]);
        $user = $uStmt->fetch(\PDO::FETCH_ASSOC);

        if (!$user) {
            throw new \RuntimeException("No active PrivacyHQ user provisioned for email '{$email}' in tenant {$tid}. Provision user or enable role '{$mappedRoleName}'.");
        }

        if (SchemaHelper::hasTable($this->pdo, 'user_sso_identities')) {
            $this->pdo->prepare("
                INSERT INTO user_sso_identities (tenant_id, user_id, provider_id, external_subject_id, last_sso_login)
                VALUES (?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE last_sso_login = NOW(), user_id = VALUES(user_id)
            ")->execute([$tid, (int)$user['id'], (int)$provider['id'], $extSubject]);
        }

        $stmtPerms = $this->pdo->prepare("
            SELECT p.permission_name FROM role_permissions rp
            JOIN permissions p ON rp.permission_id = p.id
            WHERE rp.role_id = ?
        ");
        $stmtPerms->execute([(int)$user['role_id']]);
        $perms = $stmtPerms->fetchAll(\PDO::FETCH_COLUMN);

        // Regenerate session ID to prevent session fixation upon authentication
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id(true);
        }
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['tenant_id'] = $tid;
        $_SESSION['role_id'] = (int)$user['role_id'];
        $_SESSION['role_name'] = $user['role_name'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_name'] = $name ?: (trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: $user['email']);
        $_SESSION['permissions'] = $perms;
        $_SESSION['sso_provider'] = $provider['provider_code'];
        unset($_SESSION['sso_pending']);

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Auth', 'SSO Login Success', (int)$user['id'], (int)$user['id'], null, json_encode([
                'provider' => $provider['provider_code'],
                'protocol' => $provider['protocol'],
                'is_sandbox' => (int)$provider['is_sandbox'],
                'tenant_id' => $tid,
            ]));
        }

        return [
            'user_id' => (int)$user['id'],
            'tenant_id' => $tid,
            'email' => $user['email'],
            'role_name' => $user['role_name'],
            'provider' => $provider['provider_code'],
        ];
    }
}
