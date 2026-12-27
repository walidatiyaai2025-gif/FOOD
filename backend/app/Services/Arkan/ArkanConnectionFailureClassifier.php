<?php

namespace App\Services\Arkan;

/** Classifies Arkan SQL Server failures without deciding whether to retry or switch transports. */
final class ArkanConnectionFailureClassifier
{
    public const ODBC_DRIVER_MISSING = 'odbc_driver_missing';

    public const PHP_DRIVER_MISSING = 'php_driver_missing';

    public const DNS = 'dns';

    public const TCP = 'tcp';

    public const TLS = 'tls';

    public const AUTHENTICATION = 'authentication';

    public const PERMISSION = 'permission';

    public const SCHEMA = 'schema';

    public const TIMEOUT = 'timeout';

    public const CONFIGURATION = 'configuration';

    public const DRIVER_QUERY_COMPATIBILITY = 'driver_query_compatibility';

    public const UNKNOWN = 'unknown';

    /** @var array<string,array{ar:string,en:string,remediation_ar:string,remediation_en:string,retryable:bool,layer:string}> */
    private const CATALOG = [
        self::ODBC_DRIVER_MISSING => [
            'ar' => 'برنامج تشغيل Microsoft ODBC لـ SQL Server غير مثبت على الخادم.',
            'en' => 'Microsoft ODBC Driver for SQL Server is not installed on the host.',
            'remediation_ar' => 'اطلب من مزود الاستضافة تثبيت Microsoft ODBC Driver 18 (أو 17) لـ SQL Server لنفس إصدار PHP المستخدم في الويب وCron، ثم أعد الفحص. لا تغيّر كلمة المرور.',
            'remediation_en' => 'Ask the hosting provider to install Microsoft ODBC Driver 18 (or 17) for SQL Server for the same PHP build used by web and cron, then re-run diagnostics. Do not change the password.',
            'retryable' => false,
            'layer' => 'driver',
        ],
        self::PHP_DRIVER_MISSING => [
            'ar' => 'امتداد PHP sqlsrv/pdo_sqlsrv غير مفعّل.',
            'en' => 'PHP sqlsrv/pdo_sqlsrv extension is not enabled.',
            'remediation_ar' => 'فعّل امتدادي sqlsrv وpdo_sqlsrv لنفس إصدار PHP في الويب وسطر الأوامر.',
            'remediation_en' => 'Enable the sqlsrv and pdo_sqlsrv extensions for the same PHP version in both web and CLI.',
            'retryable' => false,
            'layer' => 'driver',
        ],
        self::DNS => [
            'ar' => 'تعذر تحليل اسم خادم قاعدة البيانات (DNS).',
            'en' => 'The database host name could not be resolved (DNS).',
            'remediation_ar' => 'تحقق من اسم الخادم في إعدادات الاتصال ومن DNS لدى الاستضافة.',
            'remediation_en' => 'Verify the configured host name and the hosting DNS resolver.',
            'retryable' => true,
            'layer' => 'network',
        ],
        self::TCP => [
            'ar' => 'تعذر فتح اتصال TCP مع خادم قاعدة البيانات.',
            'en' => 'A TCP connection to the database server could not be established.',
            'remediation_ar' => 'تحقق من المنفذ 1433 والجدار الناري والسماح بعنوان IP الخاص بالاستضافة.',
            'remediation_en' => 'Verify port 1433, firewall rules and that the hosting IP address is allowed.',
            'retryable' => true,
            'layer' => 'network',
        ],
        self::TLS => [
            'ar' => 'فشل التفاوض الآمن TLS مع خادم قاعدة البيانات.',
            'en' => 'TLS negotiation with the database server failed.',
            'remediation_ar' => 'تحقق من توافق بروتوكول TLS وسلسلة الشهادة واسم الخادم. لا تعطّل التشفير أو تتجاوز التحقق من الشهادة.',
            'remediation_en' => 'Verify TLS protocol compatibility, the certificate chain and the server identity. Do not disable encryption or bypass certificate verification.',
            'retryable' => false,
            'layer' => 'tls',
        ],
        self::AUTHENTICATION => [
            'ar' => 'رفض خادم قاعدة البيانات بيانات الدخول.',
            'en' => 'The database server rejected the login credentials.',
            'remediation_ar' => 'تحقق من اسم المستخدم وكلمة المرور المحفوظة مشفرة، ومن تفعيل SQL Authentication.',
            'remediation_en' => 'Verify the stored encrypted username/password and that SQL Authentication is enabled.',
            'retryable' => false,
            'layer' => 'auth',
        ],
        self::PERMISSION => [
            'ar' => 'المستخدم متصل لكنه لا يملك صلاحية قراءة كافية.',
            'en' => 'The login connected but lacks sufficient read permission.',
            'remediation_ar' => 'امنح الحساب صلاحيات القراءة اللازمة فقط للجداول والعروض المعتمدة واكتشاف مخططها.',
            'remediation_en' => 'Grant only the read and metadata permissions needed for the approved tables and views.',
            'retryable' => false,
            'layer' => 'permission',
        ],
        self::SCHEMA => [
            'ar' => 'جدول أو عرض مطلوب غير موجود في قاعدة المصدر.',
            'en' => 'A required source table or view is missing.',
            'remediation_ar' => 'راجع قائمة الجداول والعروض المطلوبة في تقرير التشخيص.',
            'remediation_en' => 'Review the required tables and views listed in the diagnostic report.',
            'retryable' => false,
            'layer' => 'schema',
        ],
        self::TIMEOUT => [
            'ar' => 'انتهت مهلة الاتصال أو الاستعلام.',
            'en' => 'The connection or query timed out.',
            'remediation_ar' => 'أعد المحاولة لاحقاً وتحقق من زمن الاستجابة بين الاستضافة والخادم.',
            'remediation_en' => 'Retry later and check latency between the host and the server.',
            'retryable' => true,
            'layer' => 'network',
        ],
        self::CONFIGURATION => [
            'ar' => 'إعدادات الاتصال غير مكتملة أو غير صالحة.',
            'en' => 'Connection settings are incomplete or invalid.',
            'remediation_ar' => 'أكمل الخادم والمنفذ واسم قاعدة البيانات في صفحة تكامل أركان.',
            'remediation_en' => 'Complete host, port and database on the Arkan integration page.',
            'retryable' => false,
            'layer' => 'configuration',
        ],
        self::DRIVER_QUERY_COMPATIBILITY => [
            'ar' => 'عدم توافق استعلام ODBC/FreeTDS مع ربط المعاملات (SQLSTATE HY090).',
            'en' => 'ODBC/FreeTDS driver parameter-binding incompatibility (SQLSTATE HY090).',
            'remediation_ar' => 'حدّث إلى إصدار v1.0.142+ الذي يستخدم استعلامات متوافقة مع FreeTDS أو فعّل pdo_sqlsrv في بيئة CLI.',
            'remediation_en' => 'Upgrade to v1.0.142+ FreeTDS-safe query execution or enable pdo_sqlsrv in CLI.',
            'retryable' => false,
            'layer' => 'driver',
        ],
        self::UNKNOWN => [
            'ar' => 'فشل اتصال غير مصنف.',
            'en' => 'Unclassified connection failure.',
            'remediation_ar' => 'صدّر تقرير التشخيص وراجع التفاصيل المنقحة.',
            'remediation_en' => 'Export the diagnostic report and review the sanitized detail.',
            'retryable' => true,
            'layer' => 'unknown',
        ],
    ];

    /**
     * @param  list<string>  $knownSecrets
     * @return array{category:string,layer:string,sqlstate:string|null,retryable:bool,message_ar:string,message_en:string,remediation_ar:string,remediation_en:string,detail:string}
     */
    public static function classify(string|\Throwable $messageOrException, ?string $sqlState = null, array $knownSecrets = []): array
    {
        if ($messageOrException instanceof \Throwable) {
            $message = $messageOrException->getMessage();
            if ($sqlState === null && $messageOrException instanceof \PDOException && is_array($messageOrException->errorInfo ?? null)) {
                $sqlState = (string) ($messageOrException->errorInfo[0] ?? '');
            }
        } else {
            $message = $messageOrException;
        }
        $state = self::resolveSqlState($message, $sqlState);
        $category = self::category($message, $state);
        $entry = self::CATALOG[$category];

        return [
            'category' => $category,
            'layer' => $entry['layer'],
            'sqlstate' => $state,
            'retryable' => $entry['retryable'],
            'message_ar' => $entry['ar'],
            'message_en' => $entry['en'],
            'remediation_ar' => $entry['remediation_ar'],
            'remediation_en' => $entry['remediation_en'],
            'detail' => mb_substr(ArkanSecretRedactor::redact($message, $knownSecrets), 0, 500),
        ];
    }

    /** @return list<string> */
    public static function categories(): array
    {
        return array_keys(self::CATALOG);
    }

    private static function resolveSqlState(string $message, ?string $sqlState): ?string
    {
        $state = strtoupper(trim((string) $sqlState));
        if (preg_match('/^[A-Z0-9]{5}$/D', $state) === 1) {
            return $state;
        }

        if (preg_match('/SQLSTATE\[([A-Z0-9]{5})\]/i', $message, $m) === 1) {
            return strtoupper($m[1]);
        }

        return null;
    }

    private static function category(string $message, ?string $state): string
    {
        $text = strtolower($message);

        if ($state === 'IMSSP' && (str_contains($text, 'odbc driver') || str_contains($text, 'microsoft odbc'))) {
            return self::ODBC_DRIVER_MISSING;
        }

        // PDO_ODBC can report 42000 for SQL Server login rejection. Identity text
        // can itself contain TLS or SSL, so explicit authentication wins.
        if ($state === '28000' || str_contains($text, 'login failed for user') || preg_match('/\bsqlconnect:\s*18456\b/', $text) === 1) {
            return self::AUTHENTICATION;
        }

        if (str_contains($text, 'could not find driver') || str_contains($text, 'pdo_sqlsrv extension is unavailable')) {
            return self::PHP_DRIVER_MISSING;
        }

        if ($state === 'HY090' || $state === 'HY019' || str_contains($text, 'invalid string or buffer length') || str_contains($text, 'arithmetic overflow error converting')) {
            return self::DRIVER_QUERY_COMPATIBILITY;
        }

        if ($state === 'IM002' || str_contains($text, 'data source name not found')) {
            return self::ODBC_DRIVER_MISSING;
        }

        if (str_contains($text, 'invalid arkan sql connection settings')) {
            return self::CONFIGURATION;
        }

        if (str_contains($text, 'ssl') || str_contains($text, 'tls') || str_contains($text, 'certificate')) {
            return self::TLS;
        }

        if (str_contains($text, 'getaddrinfo') || str_contains($text, 'no such host') || str_contains($text, 'name or service not known') || str_contains($text, 'name resolution')) {
            return self::DNS;
        }

        if (str_contains($text, 'permission was denied') || str_contains($text, 'permission denied') || preg_match('/\b229\b/', $text) === 1) {
            return self::PERMISSION;
        }

        if ($state === '42S02' || str_contains($text, 'invalid object name')) {
            return self::SCHEMA;
        }

        if ($state === 'HYT00' || str_contains($text, 'timeout expired') || str_contains($text, 'timed out')) {
            return self::TIMEOUT;
        }

        if ($state === '08001' || $state === '08S01' || str_contains($text, 'tcp provider') || str_contains($text, 'connection refused')) {
            return self::TCP;
        }

        return self::UNKNOWN;
    }
}
