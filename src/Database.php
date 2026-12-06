<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use PDOException;

final class Database
{
    private static ?PDO $instance = null;

    /**
     * @param array{host:string,port:int,name:string,user:string,pass:string,charset:string} $config
     */
    public static function connect(array $config): PDO
    {
        if (self::$instance instanceof PDO) {
            return self::$instance;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config['host'],
            $config['port'],
            $config['name'],
            $config['charset']
        );

        try {
            self::$instance = new PDO($dsn, $config['user'], $config['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            throw new PDOException('تعذر الاتصال بقاعدة البيانات. تحقق من إعدادات config/config.php وتأكد من تشغيل MySQL.', (int)$e->getCode(), $e);
        }

        return self::$instance;
    }
}
