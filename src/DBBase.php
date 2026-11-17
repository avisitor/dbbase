<?php

declare(strict_types=1);

namespace Common\DB;

use PDO;
use PDOException;
use ReflectionClass;
use Exception;
use RuntimeException;
use Throwable;

defined('LevelDebug')      or define('LevelDebug',      100);
defined('LevelInfo')       or define('LevelInfo',       200);
defined('LevelNotice')     or define('LevelNotice',     250);
defined('LevelWarning')    or define('LevelWarning',    300);
defined('LevelError')      or define('LevelError',      400);
defined('LevelCritical')   or define('LevelCritical',   500);
defined('LevelAlert')      or define('LevelAlert',      550);
defined('LevelEmergency')  or define('LevelEmergency',  600);

abstract class DBBase {
	protected $table = '';
	protected $prefix = '';
	protected $idName = 'id';
	// Opt-in. When true, update() targets the row whose $idName matches an
	// explicitly supplied id, instead of relying on INSERT..ON DUPLICATE KEY
	// UPDATE to find it. Enable only on classes where $idName really does
	// identify exactly one row: some tables reuse `id` for a related entity,
	// or leave it blank/duplicated, and would be corrupted by an id-targeted
	// write. Default false so existing behaviour is unchanged.
	protected $updateByIdName = false;
	protected $className = '';
	protected $moduleName = '';
	protected $conn = null; // ?PDO
	protected static $defaultConn = null; // ?PDO
	/** @var callable|null */
	protected $logger = null; // fn(string $msg, string $title='')
	/** @var callable|null */
	protected static $defaultLogger = null;
	/** @var array|null */
	protected static $defaultConfig = null;

	/**
	 * When true, executeStatement() rethrows PDOException instead of logging
	 * it and returning null. Opt-in strict mode: the legacy silent behavior
	 * (log + falsy return) remains the default so existing consumers that
	 * degrade gracefully on DB errors are unaffected. Derived helpers
	 * (query(), execute(), and subclasses' executePrepared()/getDBRows())
	 * inherit the mode.
	 */
	public bool $throwOnError = false;

	protected static $cachedColumns = null;
	
	public function __construct($pdo = null, $logger = null) {
		$this->conn = $pdo ?: self::$defaultConn;
		$this->logger = $logger ?? self::$defaultLogger;
	}
	
	public function setConnection(PDO $pdo) {
        $this->conn = $pdo;
    }
	public function getConnection() {
        return $this->conn;
    }
	public static function setDefaultConnection(PDO $pdo) {
        self::$defaultConn = $pdo;
    }
	public static function getDefaultConnection() {
        return self::$defaultConn;
    }
	public static function setDefaultLogger($logger) {
        self::$defaultLogger = $logger;
        //echo "Set defaultLogger " . var_export( $logger, true ) . "\n";
    }
	
	/**
	 * Configure database connection parameters
	 * @param array $config Configuration array with keys: host, dbname, username, password, port?, socket?, charset?
	 */
	public static function setDefaultConfig(array $config) {
		self::$defaultConfig = $config;
	}
	
	public static function uniqidReal($prefix = '', $len = 13) {
		if (function_exists('random_bytes')) {
			$bytes = random_bytes((int)ceil($len / 2));
		} elseif (function_exists('openssl_random_pseudo_bytes')) {
			$bytes = openssl_random_pseudo_bytes((int)ceil($len / 2));
		} else {
			throw new Exception('no cryptographically secure random function available');
		}
		return $prefix . substr(bin2hex($bytes), 0, $len);
	}

	/**
	 * Create a PDO connection from configuration
	 *
	 * Supported config keys:
	 *   - driver: 'mysql' (default) or 'pgsql' (alias: 'type')
	 *   - dsn: full DSN override; when present, host/port/dbname/socket are
	 *     taken from the DSN itself and only username/password are required
	 *   - host, dbname, username, password, port (required unless dsn given)
	 *   - socket: mysql unix_socket DSN (optional)
	 *   - charset: mysql charset (default utf8mb4)
	 *
	 * @param array|null $config Configuration override, uses default if null
	 * @return PDO
	 * @throws Exception
	 */
	public static function createConnection(array $config = null): PDO {
		$config = $config ?: self::$defaultConfig;
		if (!$config) {
			throw new Exception('No database configuration provided');
		}

		$driver = strtolower((string)($config['driver'] ?? $config['type'] ?? 'mysql'));
		if (!in_array($driver, ['mysql', 'pgsql'], true)) {
			throw new Exception("Unsupported database driver: $driver");
		}

		$dsn = $config['dsn'] ?? null;
		if ($dsn === null) {
			$required = [ 'host', 'dbname', 'username', 'password', 'port' ];
			foreach( $required as $key ) {
				if( !isset( $config[$key] ) || !$config[$key] ) {
					throw new Exception("DB config key $key is required by DBBase, normally passed in the environment");
				}
			}

			$socket = $config['socket'] ?? null;
			$charset = $config['charset'] ?? 'utf8mb4';

			if ($driver === 'pgsql') {
				$dsn = "pgsql:host={$config['host']};port={$config['port']};dbname={$config['dbname']}";
			} elseif ($socket) {
				$dsn = "mysql:unix_socket={$socket};dbname={$config['dbname']};charset={$charset}";
			} else {
				$dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['dbname']};charset={$charset}";
			}
		} else {
			if (!isset($config['username']) || !$config['username']) {
				throw new Exception("DB config key username is required by DBBase, normally passed in the environment");
			}
			if (!isset($config['password']) || $config['password'] === '') {
				throw new Exception("DB config key password is required by DBBase, normally passed in the environment");
			}
		}
		//echo "dsn: $dsn, {$config['username']}, {$config['password']}\n";

		$options = [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			PDO::ATTR_EMULATE_PREPARES => false,
		];
		if ($driver === 'mysql') {
			$options[PDO::ATTR_CASE] = PDO::CASE_LOWER;
			$options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES utf8mb4";
		}
		// Callers may override any default PDO option (e.g. keep legacy
		// EMULATE_PREPARES behavior) via the 'options' config key.
		if (!empty($config['options']) && is_array($config['options'])) {
			$options = array_replace($options, $config['options']);
		}
		
		try {
			return new PDO($dsn, $config['username'], $config['password'], $options);
		} catch (PDOException $e) {
			throw new Exception('Database connection failed: ' . $e->getMessage() . $dsn);
		}
	}
	
	/**
	 * Initialize default connection from configuration
	 * @param array|null $config Configuration override, uses default if null
	 * @return PDO
	 */
	public static function initializeDefaultConnection(array $config = null): PDO {
		$pdo = self::createConnection($config);
		self::setDefaultConnection($pdo);
		return $pdo;
	}

	public function getFieldNames() {
        return [];
    }
    
	public function getTableColumns(): ?array {
		if (self::$cachedColumns !== null) {
			return self::$cachedColumns;
		}

		try {
			$rows = $this->query("DESCRIBE {$this->table}");
			if (!$rows) {
				self::$cachedColumns = null;
				return null;
			}
			$columns = [];
			foreach ($rows as $row) {
				if (isset($row['field'])) {
					$columns[] = strtolower($row['field']);
				} elseif (isset($row['Field'])) {
					$columns[] = strtolower($row['Field']);
				}
			}
			self::$cachedColumns = $columns ?: null;
			return self::$cachedColumns;
		} catch (Throwable $e) {
			self::$cachedColumns = null;
			return null;
		}
	}

	public function getClassName() {
		if(!$this->className) {
            $this->className = preg_replace('/^DB/','', (new ReflectionClass($this))->getShortName());
        }
		return $this->className;
	}
    
	public function getIDName() {
        return $this->idName;
    }
    
	public function getModuleName() {
        return $this->moduleName;
    }
    
    protected function get_caller_info() {
		$trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 100);
		$internalLogMethods = ['get_caller_info', 'debuglog', 'externallog', 'log', 'defaultlog'];
		$fallbackLocation = '';
		$buildCallable = static function(array $frame): string {
			$method = (string)($frame['function'] ?? '');
			$class = (string)($frame['class'] ?? '');
			if ($class !== '' && $method !== '') {
				return $class . '->' . $method . '()';
			}
			if ($method !== '' && strpos($method, 'include') !== 0 && strpos($method, 'require') !== 0) {
				return $method . '()';
			}
			return '';
		};

		foreach ($trace as $index => $frame) {
            $function = (string)($frame['function'] ?? '');
			$class = (string)($frame['class'] ?? '');
			$isInternalLogMethod = in_array($function, $internalLogMethods, true);

			$file = (string)($frame['file'] ?? '');
			$shortFile = $file !== '' ? basename($file) : '';
			$line = isset($frame['line']) ? (int)$frame['line'] : 0;
			if ($line <= 0 && isset($trace[$index + 1]['line'])) {
				$line = (int)$trace[$index + 1]['line'];
			}
			if ($file !== '' && $line > 0 && $fallbackLocation === '') {
				$location = basename($file) . ':' . $line;
				$fallbackLocation = $location;
			}

			if ($isInternalLogMethod) {
				// Wrapper frame file/line points to the real call site in user code.
				if ($shortFile !== '' && $shortFile !== 'DBBase.php' && $line > 0) {
					$callable = '';
					if (isset($trace[$index + 1]) && is_array($trace[$index + 1])) {
						$callable = $buildCallable($trace[$index + 1]);
					}
					$location = $shortFile . ':' . $line;
					return $callable !== '' ? ($location . ' ' . $callable) : $location;
				}
				continue;
			}

            if ($file === '') {
                continue;
            }

			$callable = $buildCallable($frame);

			if ($line <= 0) {
				$line = 1;
			}
			$location = $shortFile . ':' . $line;
            return $callable !== '' ? ($location . ' ' . $callable) : $location;
        }

		if ($fallbackLocation !== '') {
			return $fallbackLocation;
		}

		$scriptFile = (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
		if ($scriptFile !== '') {
			return basename($scriptFile) . ':1';
		}

		return 'unknown';
    }

    protected function defaultlog( $msg, $prefix ) {
        $msg = is_string($msg) ? $msg : var_export($msg, true);
        if( $prefix ) {
            $msg = "$prefix: $msg";
        }
        $serverPrefix = $_SERVER['SCRIPT_NAME'] ?? '';
		$callerInfo = $this->get_caller_info();
        $fullMsg = "$serverPrefix $callerInfo" . ": $msg";
        error_log( $fullMsg );
    }
    
    protected function externallog( $logger, $level, $prefix, $msg ) {
        $payload = null;
        $msg = is_string($msg) ? $msg : var_export($msg, true);
        if (!is_string($msg)) {
            $payload = $msg;
            if (is_scalar($msg) || $msg === null) {
                $msg = (string)$msg;
            } else {
                $msg = '';
            }
        }
        if( $prefix ) {
            $msg = $prefix . ($msg !== '' ? ": $msg" : '');
        }
        $serverPrefix = $_SERVER['SCRIPT_NAME'] ?? '';
		$callerInfo = $this->get_caller_info();
		$level = $level ?? LevelDebug;
        try {
            $context = [
                'file' => $serverPrefix,
                'title' => $prefix,
                'caller' => $callerInfo,
                'email' => $_SESSION["email"] ?? $_SESSION["username"] ?? '',
                'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? '',
                'request_uri' => $_SERVER['REQUEST_URI'] ?? '',
            ];
            if ($payload !== null) {
                $context['payload'] = $payload;
            }
            if( count($_SERVER['argv'] ?? []) > 0 ) {
                $context['argv'] = $_SERVER['argv'];
            }
            $logger->log( $level, $msg, $context );
        } catch (Throwable $e) {
            error_log("Failed to log via logger: " . $e->getMessage());
        }
    }
    
	public function debuglog( $msg, $prefix="", $level=LevelDebug ) {
        $logger = $this->logger ?? self::$defaultLogger;
        if ($logger instanceof \Closure) {
            $msg = is_string($msg) ? $msg : var_export($msg, true);
            $msg = "Closure at " . __FILE__ . ": " . $msg;
            $logger($level, $prefix !== '' ? "$prefix: $msg" : $msg, $context ?? []);
            return;
        }
        if ($logger && is_object($logger) && method_exists($logger, 'log')) {
            $this->externallog($logger, $level, $prefix, $msg);
        } else {
            $this->defaultlog($msg, $prefix);
        }
    }
    
	public function log($level, $msg='', $title='') {
		// Historical callers sometimes pass (message, title) where this signature
		// expects (level, message, title). A first argument that is not a valid
		// level is a message and must never be dropped, so log it as an error and
		// keep the caller's text.
		if (is_string($level) && !is_numeric($level) && !self::isLevelName($level)) {
			[$level, $msg, $title] = [LevelError, $level, $msg];
		}
		$this->debuglog( $msg, $title, $level );
	}

	private static function isLevelName($level) {
		return in_array(strtolower(trim($level)), [
			'debug', 'info', 'notice', 'warning',
			'error', 'critical', 'alert', 'emergency',
		], true);
	}

	protected function ensureConn() {
		if(!$this->conn) {
			if (self::$defaultConn) { 
				$this->conn = self::$defaultConn; 
			} elseif (self::$defaultConfig) {
				// Auto-initialize connection from config when first needed
				self::$defaultConn = self::createConnection(self::$defaultConfig);
				$this->conn = self::$defaultConn;
			} else { 
				throw new RuntimeException('No PDO connection set and no configuration provided'); 
			}
		}
	}

	public function executeStatement($sql, $values=null) {
		$this->debuglog($sql, "sql");
		if( $values ) {
			$this->debuglog($values, "values");
		}
		$this->ensureConn();
		try {
			$stmt = $this->conn->prepare($sql);
			if($values) {
                $stmt->execute($values);
            } else {
                $stmt->execute();
            }
			return $stmt;
		} catch (PDOException $e) {
			if ($this->throwOnError) {
				throw $e;
			}
			$this->debuglog($e->getMessage(), 'sql error', LevelError);
			return null;
		}
	}

	public function query($sql, $values=null) {
		$stmt = $this->executeStatement($sql,$values);
		if( !$stmt ) {
            return [];
        }
		$stmt->setFetchMode(PDO::FETCH_ASSOC);
		return $stmt->fetchAll() ?: [];
	}

	public function execute($sql, $values=null) {
		$stmt = $this->executeStatement($sql,$values);
		return $stmt ? 0 : 1;
	}

	// --- Convenience helpers preserved from legacy DBBase ---
	protected function getOne($sql, $values=null) {
		$rows = $this->query($sql, $values);
		return ($rows && isset($rows[0])) ? $rows[0] : [];
	}
    
	protected function firstValue($sql, $values = [], $key = null, $default = 0) {
		$rows = $this->query($sql, $values);
		if (!$rows || count($rows) === 0) {
            return $default;
        }
		if ($key !== null) {
            return isset($rows[0][$key]) ? $rows[0][$key] : $default;
        }
		foreach ($rows[0] as $k => $v) {
            return $v;
        }
		return $default;
	}
    
	protected function buildDateRangeClause($from = '', $to = '', $field = 'date', $fromParam = ':__from', $toParam = ':__to') {
		$parts = []; $values = [];
		if ($from) {
            $parts[] = $field . ' >= ' . $fromParam; $values[$fromParam] = $from;
        }
		if ($to) {
            $parts[] = $field . ' <= ' . $toParam;   $values[$toParam] = $to;
        }
		$clause = count($parts) ? (' where ' . implode(' and ', $parts)) : '';
		return [$clause, $values];
	}
    
	public function getAllByDateRange($from = '', $to = '', $dateField = 'date', $orderBy = '') {
		list($where, $values) = $this->buildDateRangeClause($from, $to, $dateField);
		$sql = "select * from {$this->table}{$where}";
        if ($orderBy) {
            $sql .= " order by $orderBy";
        }
		return $this->query($sql, $values);
	}
    
	public function appendDateRangeToSql($sql, $from = '', $to = '', $dateField = 'date', $fromParam = ':__from', $toParam = ':__to') {
		list($clause, $values) = $this->buildDateRangeClause($from, $to, $dateField, $fromParam, $toParam);
		if (!$clause) {
            return [$sql, []];
        }
		$hasWhere = stripos($sql, ' where ') !== false;
		if ($hasWhere) {
            $clause = preg_replace('/^\s*where\s+/i', ' and ', $clause); return [$sql . $clause, $values];
        }
		return [$sql . $clause, $values];
	}
    
	protected function buildInClause($field, $list, $paramBase = 'in') {
		if (!is_array($list) || count($list) === 0) {
            return ['', []];
        }
		$placeholders = []; $values = [];
		foreach (array_values($list) as $i => $val) {
            $ph = ':' . $paramBase . $i; $placeholders[] = $ph; $values[$ph] = $val;
        }
		$clause = $field . ' in (' . implode(',', $placeholders) . ')';
		return [$clause, $values];
	}

    // Sometimes overridden by derived classes
	public function processRecord($record) {
        return $record;
    }
    
	public function processRecords($records) {
        for($i = 0; $i < count($records); $i++) {
            $records[$i] = $this->processRecord($records[$i]);
        }
        return $records;
    }

	// CRUD helpers
	/**
	 * Update the single existing row identified by $idName = $id.
	 *
	 * Returns null when no such row exists, so the caller can fall back to
	 * creating it. Returns [] on failure, including the ambiguous case where
	 * more than one row shares the id - an id-targeted write is only safe when
	 * it addresses exactly one row.
	 */
	protected function updateExistingRowById($answers, $id, $table, $idName) {
		$idParam = ':__dbbase_row_id';
		$probe = $this->query(
			"select {$idName} from {$table} where {$idName} = {$idParam} limit 2",
			[$idParam => $id]
		);
		if (count($probe) === 0) {
			return null; // caller creates it instead
		}
		if (count($probe) > 1) {
			$this->debuglog("updateExistingRowById: {$table}.{$idName} '{$id}' matches " .
					   count($probe) . " rows; refusing an ambiguous update", 'update', LevelError);
			return [];
		}

		// Never rewrite the identifier itself
		$set = $answers;
		unset($set[$idName]);
		if (empty($set)) {
			$this->debuglog("updateExistingRowById: no updatable fields supplied for " .
					   "{$table}.{$idName} '{$id}'", 'update', LevelError);
			return [];
		}

		$updates = array_map(fn($k) => "{$k} = :{$k}", array_keys($set));
		$sql = "UPDATE {$table} SET " . implode(',', $updates) . " WHERE {$idName} = {$idParam}";
		$result = $this->executeStatement($sql, array_merge($set, [$idParam => $id]));
		if ($result === null) {
			return [];
		}
		$set[$idName] = $id;
		return $set;
	}

    // upsert - inserts unless there is an existing primary key or unique value, in which case it updates
	public function updateOneDBRecord($potential, $params, $table, $prefix='', $idName='id', $criteria='') {
		// Filter $params down to only the keys in $potential
		$answers = array_filter(
			$params,
			fn($k) => in_array($k, $potential, true),
			ARRAY_FILTER_USE_KEY
		);
		$hadExplicitId = isset($params[$idName]) && $params[$idName];
		if( !$hadExplicitId ) {
			// Generate an ID if necessary
			$answers[$idName] = $params[$idName] = $this->uniqidReal( $prefix );
		}

		// Opt-in: when $idName genuinely identifies a single row, target that row
		// directly. The default INSERT..ON DUPLICATE KEY UPDATE path below can only
		// match on a declared unique key, so a partial update (e.g. one edited cell)
		// silently fails on tables whose unique key is not carried in $params.
		// Off by default so existing consumers keep their current behaviour.
		if ($this->updateByIdName && $hadExplicitId && !$criteria) {
			$updated = $this->updateExistingRowById($answers, $params[$idName], $table, $idName);
			if ($updated !== null) {
				return $updated;
			}
			// Row does not exist yet - fall through and create it. Make sure the
			// caller-supplied id is actually stored rather than only reported back.
			$answers[$idName] = $params[$idName];
		}

		if ($criteria) {
			$updates = array_map(fn($k) => "{$k} = :{$k}", array_keys($answers));
			$sql = "UPDATE {$table} SET " . implode(',', $updates) . " WHERE {$criteria}";
			$result = $this->executeStatement($sql, $answers);
			if ($result === null) {
				return [];
			}
			if (!empty($answers) && isset($params[$idName]) && $params[$idName] && !isset($answers[$idName])) {
				$answers[$idName] = $params[$idName];
			}
			return $answers;
		}

        $keys = implode(',', array_keys($answers));
        $values = ':' . implode(',:', array_keys($answers));
        
        // Base INSERT
        $sql = "INSERT INTO {$table} ({$keys}) VALUES ({$values})";

        // Optional WHERE clause
        if ($criteria) {
            $sql .= " WHERE {$criteria}";
        }

        // ON DUPLICATE KEY UPDATE
        $updates = array_map(fn($k) => "{$k} = :{$k}", array_keys($answers));
        $sql .= " ON DUPLICATE KEY UPDATE " . implode(',', $updates);

        $result = $this->executeStatement($sql, $answers);
        if( $result == NULL ) {
            $answers = [];
        }
		if (!empty($answers) && isset($params[$idName]) && $params[$idName] && !isset($answers[$idName])) {
			$answers[$idName] = $params[$idName];
		}
        return $answers; // empty array on failure
    }

    // For legacy compatibiltiy
	public function insertOneDBRecord($potential, $params, $table, $prefix='id', $idName='id') {
        // updateOneDBRecord does an upsert
        return $this->updateOneDBRecord( $potential, $params, $table, $prefix, $idName );
	}

	// Common getters
	public function getBy($key, $value, $multiple=true) {
		$sql = "select * from {$this->table} where $key = :value";
        $rows = $this->query( $sql, [':value'=>$value] );
		if(!$multiple) {
            return ($rows && isset($rows[0])) ? $rows[0] : [];
        }
        return $rows;
	}
    
	public function getById($id){
        return $this->getBy($this->idName, $id, false);
    }
    
	public function getByEmail($email, $fromdate='') {
        return $this->getBy('email',$email,false);
    }
    
	/**
	 * Flexible getAll supporting optional params:
	 * - ['from' => 'YYYY-MM-DD', 'to' => 'YYYY-MM-DD', 'dateField' => 'date', 'orderBy' => '...']
	 */
	public function getAll($params = []){
		if (is_array($params)) {
			$from = $params['from'] ?? '';
			$to = $params['to'] ?? '';
			$dateField = $params['dateField'] ?? 'date';
			$orderBy = $params['orderBy'] ?? '';
			if ($from || $to) {
				return $this->getAllByDateRange($from, $to, $dateField, $orderBy);
			}
		}
		return $this->query("select * from {$this->table}");
	}
    
	public function delete($id) {
        return $this->deleteBy($this->idName,$id);
    }
    
	public function deleteBy($key,$value) {
        $sql="delete from {$this->table} where $key = :v";
        return $this->execute($sql,[':v'=>$value]);
    }

	// upsert using class-defined table, field names and id prefix
	public function update($params) {
		$this->debuglog($params);
		// Use expandName if available globally, otherwise just use params as-is
		$processedParams = function_exists('expandName') ? expandName($params) : $params;
		return $this->updateOneDBRecord($this->getFieldNames(), $processedParams, $this->table, $this->prefix, $this->getIDName());
	}

    // Small helper used by scripts/tests; keeps legacy behavior
    public function getSomeIDs($count) {
        $count = (int)$count;
        if ($count <= 0) return [];
        $sql = "select {$this->idName} from {$this->table} limit $count";
        $records = $this->query($sql);
        return array_column($records, $this->idName);
    }
}

