<?php

namespace App\Controllers\Website;

use App\Controllers\BaseController;
use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\HTTP\ResponseInterface;
use App\Models\Orders;
use App\Models\CarrinhoItensModel;
use App\Helpers\Core;

class NumberGenerator extends BaseController
{
    private const CACHE_KEY_PREFIX = 'number_generator_used_';
    private const CACHE_TTL = 900; // seconds
    private const CACHE_VALIDATE_INTERVAL = 300; // seconds
    private const CACHE_MAX_NUMBERS_IN_ARRAY = 50000;
    private const CACHE_APPEND_BYPASS_BATCH_SIZE = 1000;

    private ?CacheInterface $cache = null;
    private bool $cacheUnavailable = false;
    private ?string $instanceKey = null;
    private ?string $dbGroup = null; // null = usa defaultGroup do config (tests em CI_ENVIRONMENT=testing, default em produção)

    public function setDatabaseGroup(?string $dbGroup): self
    {
        $this->dbGroup = $dbGroup; // null → CI4 usa config()->defaultGroup
        return $this;
    }

    public function index()
    {
        //
    }

    public function capturaNumerosUtilizados($produtoId, bool $forceRefresh = false)
    {
        $cache = $this->getCacheService();
        $cacheKey = $cache instanceof CacheInterface ? $this->buildCacheKey($produtoId) : null;

        $cached = null;

        if (!$forceRefresh && $cache instanceof CacheInterface && $cacheKey !== null) {
            try {
                $cached = $cache->get($cacheKey);
            } catch (\Throwable $e) {
                log_message('warning', '[GERADOR] Falha ao ler cache: ' . $e->getMessage());
                $cached = null;
            }

            if (is_array($cached) && isset($cached['numbers'])) {
                $validatedAt = (int) ($cached['validated_at'] ?? 0);
                if ($validatedAt > 0 && (time() - $validatedAt) < self::CACHE_VALIDATE_INTERVAL) {
                    return $cached['numbers'];
                }
            }
        }

        $numbers = $this->loadUsedNumbersFromDatabase($produtoId);

        $this->storeNumbersInCache($cache, $cacheKey, $numbers, time(), $produtoId);

        return $numbers;
    }

    private ?string $lastLockType = null;

    /**
     * Adquire lock exclusivo para um produto usando Redis SET NX.
     * Retorna o token do lock com prefixo "redis:" ou "file:" indicando o tipo.
     * Se Redis cair durante a tentativa, faz fallback imediato para flock
     * (em vez de ficar 30s retentando e deixar o pedido vazio).
     */
    private function acquireLock(string $produtoId, int $ttlSeconds = 30): ?string
    {
        $token   = uniqid('lock_', true);
        $lockKey = 'ng:lock:' . $this->resolveInstanceKey() . ':' . $produtoId;

        $redis = $this->getRedisClient();
        if ($redis !== null) {
            try {
                $result = $redis->set($lockKey, $token, 'EX', $ttlSeconds, 'NX');
                // Predis: Status('OK') em sucesso, null quando a chave já existe (NX)
                if ($result !== null && (string) $result === 'OK') {
                    $this->lastLockType = 'redis';
                    return 'redis:' . $token;
                }
                // Lock está sendo mantido por outro processo — retorna null normalmente
                $this->lastLockType = 'redis';
                return null;
            } catch (\Throwable $e) {
                // Conexão perdida — não retentar via Redis; mudar para flock imediatamente
                log_message('warning', '[GERADOR] Redis lock falhou (conexão), usando flock: ' . $e->getMessage());
                $this->redisMarkUnavailable();
            }
        }

        // Fallback: flock em arquivo (atômico via kernel)
        $this->lastLockType = 'file';
        return $this->acquireFileLock($produtoId) ? ('file:' . $token) : null;
    }

    private function releaseLock(string $produtoId, string $token): void
    {
        if (str_starts_with($token, 'redis:')) {
            $realToken = substr($token, 6);
            $lockKey   = 'ng:lock:' . $this->resolveInstanceKey() . ':' . $produtoId;

            // Usa o cliente em cache SE ainda disponível.
            // Se redisMarkUnavailable() foi chamado dentro do try block (ex: storeBitset falhou),
            // $this->redisClient foi zerado — precisamos de uma conexão nova de emergência
            // para garantir que o lock seja liberado e não fique preso até o TTL (30s).
            $redis = $this->redisClient; // acesso direto, sem verificar redisUnavailable
            if ($redis === null && class_exists(\Predis\Client::class)) {
                try {
                    $host   = env('REDIS_HOST', '127.0.0.1');
                    $port   = (int) env('REDIS_PORT', 6379);
                    $pass   = env('REDIS_PASSWORD')
                        ?: env('PREDIS_PASSWORD')
                        ?: (getenv('REDIS_PASSWORD') ?: null)
                        ?: (getenv('PREDIS_PASSWORD') ?: null);

                    $params = [
                        'host'               => $host,
                        'port'               => $port,
                        'timeout'            => 0.3,  // só para liberar o lock
                        'read_write_timeout' => 0.5,
                        'password'           => $pass,
                    ];

                    $emergency = new \Predis\Client($params);
                    $emergency->ping();
                    $redis = $emergency;
                } catch (\Throwable $e) {
                    // Redis genuinamente fora — o lock vai expirar pelo TTL (30s)
                    log_message('warning', '[GERADOR] releaseLock: sem Redis disponível, lock expira via TTL.');
                    return;
                }
            }

            if ($redis !== null) {
                try {
                    $current = $redis->get($lockKey);
                    if ($current !== null && (string) $current === $realToken) {
                        $redis->del([$lockKey]);
                    }
                } catch (\Throwable $e) {
                    log_message('warning', '[GERADOR] Redis release lock falhou (TTL vai expirar): ' . $e->getMessage());
                }
            }
            return;
        }

        // Prefixo "file:" — libera flock
        $this->releaseFileLock($produtoId);
    }

    private ?array $fileLocks = [];

    private function acquireFileLock(string $produtoId): bool
    {
        $lockDir = WRITEPATH . 'cache';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }
        $path = $lockDir . '/ng_lock_' . $this->resolveInstanceKey() . '_' . preg_replace('/[^a-z0-9_]/i', '_', $produtoId) . '.lock';
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return false;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        $this->fileLocks[$produtoId] = $handle;
        return true;
    }

    private function releaseFileLock(string $produtoId): void
    {
        if (!empty($this->fileLocks[$produtoId])) {
            @flock($this->fileLocks[$produtoId], LOCK_UN);
            @fclose($this->fileLocks[$produtoId]);
            unset($this->fileLocks[$produtoId]);
        }
    }

    /**
     * Método para gerar números via API
     * 
     * @param string $product_id ID do produto
     * @param string $code Código do pedido
     * @param array $all_lucky_numbers Números já gerados
     * @param int $total_numbers_generated Quantidade de números a serem gerados
     * @param bool $notificar Se deve enviar notificações (default: true)
     * @return ResponseInterface Retorna true se a geração for bem-sucedida, false caso contrário
     */
    public function generateApi(): ResponseInterface
    {
        $validator = \Config\Services::validation();
        $rules = [
            'client' => 'required',
            'client.nome' => 'required|string|min_length[2]|max_length[255]',
            'client.cpf' => 'required|string|min_length[10]',
            'client.telefone' => 'required|string|min_length[10]',
            'client.email' => 'required|valid_email',
            'product_id' => 'required|numeric|greater_than[0]',
            'total_numbers_generated' => 'required|numeric|greater_than[0]'
        ];

        $rules_errors = [
            'client' => [
                'required' => 'Os dados do cliente são obrigatórios.'
            ],
            'client.nome' => [
                'required' => 'O nome do cliente é obrigatório.',
                'string' => 'O nome do cliente deve ser uma string.',
                'min_length' => 'O nome do cliente deve ter mais de 2 caracteres.',
                'max_length' => 'O nome do cliente deve ter menos de 255 caracteres.'
            ],
            'client.cpf' => [
                'required' => 'O CPF do cliente é obrigatório.',
                'string' => 'O CPF do cliente deve ser uma string.',
                'min_length' => 'O CPF do cliente deve ter mais de 10 caracteres.'
            ],
            'client.telefone' => [
                'required' => 'O telefone do cliente é obrigatório.',
                'string' => 'O telefone do cliente deve ser uma string.',
                'min_length' => 'O telefone do cliente deve ter mais de 10 caracteres.'
            ],
            'client.email' => [
                'required' => 'O email do cliente é obrigatório.',
                'valid_email' => 'O email do cliente deve ser um endereço de email válido.'
            ],
            'product_id' => [
                'required' => 'O ID do produto é obrigatório.',
                'numeric' => 'O ID do produto deve ser um número.',
                'greater_than' => 'O ID do produto deve ser maior que zero.'
            ],
            'total_numbers_generated' => [
                'required' => 'A quantidade de números a serem gerados é obrigatória.',
                'numeric' => 'A quantidade de números a serem gerados deve ser um número.',
                'greater_than' => 'A quantidade de números a serem gerados deve ser maior que zero.'
            ]
        ];

        $data = $this->request->getJSON(true);

        if (!$validator->setRules($rules, $rules_errors)->run($data)) {
            return $this->response->setJSON(['errors' => $validator->getErrors()])->setStatusCode(400);
        }

        $cliente = $data['client'];
        $nome = $cliente['nome'];
        $cpf = $cliente['cpf'];
        $telefone = $cliente['telefone'];
        $email = $cliente['email'];

        $hash = Core::hashClient($cpf);
        $header = $this->request->getHeaderLine('X-Secret-Key');
        $indepondent = $this->request->getHeaderLine('X-Independent-Key');

        if (empty($header) || Core::checkHash($header, $hash) === false) {
            return $this->response->setJSON(['error' => 'Chave secreta inválida.'])->setStatusCode(403);
        }

        if (empty($indepondent) || Core::checkIndependentHash($indepondent) === true) {
            return $this->response->setJSON(['error' => 'Chave independente inválida.'])->setStatusCode(403);
        }

        $usuarioModel = new \App\Models\UsuarioModel();

        $cliente = $usuarioModel->where('email', $email)
            ->orWhere('cpf', $cpf)
            ->orWhere('telefone', $telefone)
            ->first();

        if (!$cliente) {
            // Criar novo cliente
            $clienteData = [
                'nome' => $nome,
                'cpf' => $cpf,
                'telefone' => $telefone,
                'email' => $email,
                'senha' => password_hash(bin2hex(random_bytes(4)), PASSWORD_BCRYPT),
                'dataCadastro' => date('Y-m-d H:i:s')
            ];

            $usuarioModel->insert($clienteData);
            $cliente = $usuarioModel->where('email', $email)->first();
        }

        $dataOrder = [
            'customer' => $cliente,
            'cart' => [
                [
                    'product_id' => $data['product_id'],
                    'quantity' => $data['total_numbers_generated']
                ]
            ],
            'independent_hash' => $indepondent
        ];

        $paymentController = new PaymentsController();
        $order = $paymentController->apiOrder($dataOrder);
        $order_response = json_decode($order->getBody(), true);
        if ($order_response['status'] === 'success') {
            $order_id = $order_response['orderId'];
        } else {
            return $this->response->setJSON(['error' => 'Não foi possível criar o pedido.: ' . $order_response['message']])->setStatusCode(500);
        }

        return $this->response->setJSON([
            'success' => $this->generate(
                (string) $data['product_id'],
                $order_id,
                [],
                (int) $data['total_numbers_generated'],
                true
            ),
            'order_id' => $order_id
        ]);
    }

    public function generate(string $product_id, string $code, array $all_lucky_numbers, int $total_numbers_generated, bool $notificar = true)
    {
        $time_start = microtime(true);
        $db = \Config\Database::connect($this->dbGroup);

        // --- LOCK por produto (Redis NX ou flock) ---
        $lockToken    = null;
        $lockAttempts = 0;
        $maxLockAttempts = 600; // até ~60s: Redis retry a 200ms, flock retry a 100ms
        while ($lockToken === null && $lockAttempts < $maxLockAttempts) {
            $lockToken = $this->acquireLock($product_id);
            if ($lockToken === null) {
                $lockAttempts++;
                // flock é local (libera em ~ms); Redis tem latência de rede
                $usSleep = str_starts_with($this->lastLockType ?? '', 'redis') ? 200_000 : 100_000;
                usleep($usSleep);
            }
        }

        if ($lockToken === null) {
            log_message('error', "[GERADOR] Timeout ao aguardar lock para produto {$product_id}, pedido {$code}.");
            return false;
        }

        try {
            // 1. Configurações do produto
            $row = $db->query("SELECT qtd_numeros FROM produtos WHERE id = ?", [$product_id])->getRow();
            if (!$row) {
                return false;
            }

            $maxPossible = (int) $row->qtd_numeros;
            $maxIndex    = $maxPossible - 1;
            $padLength   = strlen((string) $maxIndex);

            // 2. Números já usados — bitset compacto (~1.25 MB para 10M números)
            //    Evita carregar 2M strings PHP em memória (que causaria OOM).
            $usedBitset = $this->loadUsedBitset($product_id, $maxPossible);

            // 3. Números já no pedido
            $orderRow = $db->query("SELECT numeros FROM orders WHERE id = ?", [$code])->getRow();
            $currentOrderNumbers = [];
            if ($orderRow && !empty($orderRow->numeros)) {
                foreach (explode(',', $orderRow->numeros) as $n) {
                    $n = trim((string) $n);
                    if ($n !== '') {
                        $currentOrderNumbers[] = $n;
                        $this->bsSet($usedBitset, (int) $n);
                    }
                }
            }

            $quantidadeFaltante = $total_numbers_generated - count($currentOrderNumbers);
            if ($quantidadeFaltante <= 0) {
                log_message('info', "Pedido $code já está completo.");
                return true;
            }

            // 4. Gerar novos números (sem colisão via bitset O(1) por candidato)
            $novosGerados  = [];
            $tentativas    = 0;
            $maxTentativas = max($quantidadeFaltante * 8, 100);

            while (count($novosGerados) < $quantidadeFaltante && $tentativas < $maxTentativas) {
                $tentativas++;
                $randInt   = mt_rand(0, $maxIndex);
                $candidate = str_pad((string) $randInt, $padLength, '0', STR_PAD_LEFT);
                if (!$this->bsGet($usedBitset, $randInt)) {
                    $novosGerados[] = $candidate;
                    $this->bsSet($usedBitset, $randInt);
                }
            }

            if (count($novosGerados) < $quantidadeFaltante) {
                log_message('error', "[GERADOR] Não foi possível gerar todos os números para pedido {$code}.");
                return false;
            }

            // 5. Persistir
            $listaFinal = array_values(array_unique(
                array_map('strval', array_merge($currentOrderNumbers, $novosGerados)),
                SORT_STRING
            ));
            $db->table('orders')->where('id', $code)->update(['numeros' => implode(',', $listaFinal)]);

            // 6. Atualizar bitset (arquivo + Redis best-effort)
            $this->storeBitset($product_id, $usedBitset);

            // 7. Atualizar CI4 cache (array de strings) com os novos números
            //    Passa listaFinal (currentOrderNumbers + novosGerados) para que a seed
            //    inicial do cache contenha todos os números do pedido, incluindo
            //    pré-existentes. array_unique no appendToNumbersCache garante sem duplicatas.
            if (!empty($listaFinal)) {
                $this->appendToNumbersCache($product_id, $listaFinal);
            }

            log_message('info', "[GERADOR] pedido={$code} gerados=" . count($novosGerados) . ' ms=' . round((microtime(true) - $time_start) * 1000, 2));
            return true;

        } finally {
            $this->releaseLock($product_id, $lockToken);
        }
    }

    public function forceGenerate(int $order_id, bool $response = true): ResponseInterface|null
    {
        log_message('info', "=== FORÇA GERAÇÃO - Order ID: $order_id ===");

        // Forçar a geração de números para um produto específico
        $ordersModel = new Orders();
        $order = $ordersModel->where('id', $order_id)->where('status', 'paid')->first();

        if (!$order) {
            log_message('error', "Pedido não encontrado: $order_id");
            return $this->response->setJSON(['error' => 'Pedido não encontrado.']);
        }

        $numerosJaGerados = $order['numeros'];
        $carrinhoId = $order['carrinhoId'];

        $carrinhoItensModel = new CarrinhoItensModel();
        $result = $carrinhoItensModel->where('carrinhoId', $carrinhoId)->findAll();

        if (empty($result)) {
            log_message('error', "Carrinho vazio: $carrinhoId");
            return $this->response->setJSON(['error' => 'Nenhum item encontrado no carrinho.']);
        }

        $quantidadeParaGerar = 0;
        $idProduto = 0;

        foreach ($result as $item) {
            $quantidadeParaGerar += intval($item['quantidade']);
            $idProduto = $item['produtoId'];
        }

        log_message('info', "Produto: $idProduto | Quantidade: $quantidadeParaGerar");

        if ($idProduto <= 0 || $quantidadeParaGerar <= 0) {
            log_message('error', "Dados inválidos - Produto: $idProduto, Qtd: $quantidadeParaGerar");
            return $this->response->setJSON(['error' => 'Dados inválidos para geração de números.']);
        }

        // CORRIGIDO: Processa números já gerados mantendo zeros
        $all_lucky_numbers = [];
        if (!empty($numerosJaGerados)) {
            $numeros_raw = explode(',', $numerosJaGerados);
            foreach ($numeros_raw as $numero) {
                $numero_limpo = trim($numero);
                if ($numero_limpo !== '') {
                    $all_lucky_numbers[] = $numero_limpo;
                }
            }
        }

        $product_id = $idProduto;
        $code = $order['id'];

        $success = $this->generate($product_id, $code, $all_lucky_numbers, $quantidadeParaGerar, false);

        if ($success) {
            log_message('info', "Força geração concluída com sucesso");
            if ($response) {
                return $this->response->setJSON(['success' => true, 'message' => 'Números gerados com sucesso.']);
            }
        } else {
            log_message('error', "Falha na força geração");
            if ($response) {
                return $this->response->setJSON(['error' => 'Erro ao gerar números.']);
            }
        }

        return null;
    }

    private function getCacheService(): ?CacheInterface
    {
        if ($this->cacheUnavailable) {
            return null;
        }

        if ($this->cache instanceof CacheInterface) {
            return $this->cache;
        }

        try {
            $service = cache();
        } catch (\Throwable $e) {
            log_message('warning', '[GERADOR] Cache indisponível: ' . $e->getMessage());
            $this->cacheUnavailable = true;
            return null;
        }

        if ($service instanceof CacheInterface) {
            $this->cache = $service;
            return $this->cache;
        }

        $this->cacheUnavailable = true;
        return null;
    }

    /**
     * Appenda números recém-gerados ao CI4 cache sem reconstruir do banco.
     * Se o cache estiver vazio, cria uma entrada nova. O TTL é renovado.
     * A integridade é garantida pelo bitset; este cache serve apenas para leituras rápidas.
     */
    private function appendToNumbersCache(string $produtoId, array $newNumbers): void
    {
        $newCount = count($newNumbers);
        if ($newCount === 0) {
            return;
        }

        $cache = $this->getCacheService();
        if (!$cache instanceof CacheInterface) {
            return;
        }

        $cacheKey = $this->buildCacheKey($produtoId);

        try {
            if ($newCount >= self::CACHE_APPEND_BYPASS_BATCH_SIZE) {
                $this->invalidateNumbersCache($produtoId, $cache, $cacheKey);
                log_message('info', '[GERADOR] appendToNumbersCache bypass por lote grande (produto=' . $produtoId . ', novos=' . $newCount . ').');
                return;
            }

            $existing = $cache->get($cacheKey);
            $current  = (is_array($existing) && isset($existing['numbers'])) ? $existing['numbers'] : [];

            $currentCount = is_array($current) ? count($current) : 0;
            if (($currentCount + $newCount) > self::CACHE_MAX_NUMBERS_IN_ARRAY) {
                $this->invalidateNumbersCache($produtoId, $cache, $cacheKey);
                log_message('info', '[GERADOR] appendToNumbersCache invalidado por limite de memória (produto=' . $produtoId . ', atual=' . $currentCount . ', novos=' . $newCount . ').');
                return;
            }

            $mergedMap = [];
            foreach ($current as $number) {
                $number = trim((string) $number);
                if ($number !== '') {
                    $mergedMap[$number] = true;
                }
            }

            foreach ($newNumbers as $number) {
                $number = trim((string) $number);
                if ($number !== '') {
                    $mergedMap[$number] = true;
                }
            }

            $merged = array_keys($mergedMap);

            // validated_at: Se o cache já existia, mantém o timestamp original para não adiar
            // a próxima revalidação completa do banco. Se era vazio, define agora.
            $validatedAt = (is_array($existing) && isset($existing['validated_at']))
                ? (int) $existing['validated_at']
                : time();
            $this->storeNumbersInCache($cache, $cacheKey, $merged, $validatedAt, $produtoId);
        } catch (\Throwable $e) {
            log_message('info', '[GERADOR] appendToNumbersCache falhou (ignorado): ' . $e->getMessage());
        }
    }

    private function storeNumbersInCache(?CacheInterface $cache, ?string $cacheKey, array $numbers, ?int $validatedAt, $produtoId): void
    {
        if (!$cache instanceof CacheInterface || $cacheKey === null) {
            return;
        }

        $numbersCount = count($numbers);
        if ($numbersCount > self::CACHE_MAX_NUMBERS_IN_ARRAY) {
            $this->invalidateNumbersCache((string) $produtoId, $cache, $cacheKey);
            log_message('info', '[GERADOR] storeNumbersInCache ignorado por limite de memória (produto=' . $produtoId . ', total=' . $numbersCount . ').');
            return;
        }

        $payload = [
            'numbers'      => $numbers,   // já é array indexado de strings únicas
            'numbers_count' => $numbersCount,
            'validated_at' => $validatedAt,
            'updated_at'   => time(),
        ];

        try {
            $saved = $cache->save($cacheKey, $payload, self::CACHE_TTL);
        } catch (\Throwable $e) {
            log_message('warning', '[GERADOR] Erro ao salvar cache para o produto ' . $produtoId . ': ' . $e->getMessage());
            return;
        }

        if (!$saved) {
            log_message('warning', '[GERADOR] Falha ao armazenar números no cache para o produto ' . $produtoId);
        }
    }

    private function invalidateNumbersCache(string $produtoId, ?CacheInterface $cache = null, ?string $cacheKey = null): void
    {
        $cache = $cache ?? $this->getCacheService();
        if (!$cache instanceof CacheInterface) {
            return;
        }

        $key = $cacheKey ?? $this->buildCacheKey($produtoId);

        try {
            $cache->delete($key);
        } catch (\Throwable $e) {
            log_message('info', '[GERADOR] invalidateNumbersCache falhou (ignorado): ' . $e->getMessage());
        }
    }

    private function buildCacheKey($produtoId): string
    {
        return self::CACHE_KEY_PREFIX . $this->resolveInstanceKey() . '_' . $produtoId;
    }

    private function resolveInstanceKey(): string
    {
        if ($this->instanceKey !== null) {
            return $this->instanceKey;
        }

        $rawKey = env('app.instanceSlug') ?? env('APP_INSTANCE_KEY');

        if (!$rawKey) {
            $databaseName = env('database.default.database') ?? env('DATABASE_DEFAULT_DATABASE');
            if ($databaseName) {
                $rawKey = $databaseName;
            }
        }

        if (!$rawKey) {
            $databaseGroup = env('database.defaultGroup') ?? env('DATABASE_DEFAULT_GROUP');
            if (! $databaseGroup) {
                $databaseGroup = config('Database')->defaultGroup ?? 'default';
            }
            $rawKey = $databaseGroup;
        }

        if (!$rawKey) {
            $appConfig = config('App');
            if ($appConfig instanceof \Config\App && $appConfig->baseURL !== '') {
                $rawKey = parse_url($appConfig->baseURL, PHP_URL_HOST) ?: $appConfig->baseURL;
            }
        }

        if (!$rawKey) {
            $rawKey = ENVIRONMENT;
        }

        if (!$rawKey) {
            $rawKey = 'default';
        }

        $normalized = strtolower($rawKey);
        $normalized = preg_replace('/[^a-z0-9]+/', '_', $normalized);
        $normalized = trim((string) $normalized, '_');

        if ($normalized === '') {
            $normalized = 'default';
        }

        $this->instanceKey = $normalized;

        return $this->instanceKey;
    }

    private function loadUsedNumbersFromDatabase($produtoId): array
    {
        $db        = \Config\Database::connect($this->dbGroup);
        $numbersMap = []; // num => first pedido_id
        $lastId    = 0;
        $chunkSize = 500;

        while (true) {
            $rows = $db->query("
                SELECT o.id AS pedido_id, o.numeros
                FROM `orders` o
                INNER JOIN `carrinho_itens` ci ON o.carrinhoId = ci.carrinhoId
                WHERE ci.produtoId = ?
                  AND o.id > ?
                  AND o.numeros IS NOT NULL
                  AND o.numeros != ''
                GROUP BY o.id
                ORDER BY o.id ASC
                LIMIT ?
            ", [$produtoId, $lastId, $chunkSize])->getResultArray();

            if (empty($rows)) {
                break;
            }

            foreach ($rows as $row) {
                $pedidoId = (int) $row['pedido_id'];
                foreach (explode(',', (string) $row['numeros']) as $numero) {
                    $n = trim($numero);
                    if ($n !== '') {
                        if (isset($numbersMap[$n])) {
                            // Duplicata detectada entre pedidos
                            log_message('error', "[GERADOR] Duplicata para produto {$produtoId}: número {$n} no pedido {$pedidoId} já existia no pedido {$numbersMap[$n]}");
                        } else {
                            $numbersMap[$n] = $pedidoId;
                        }
                    }
                }
                $lastId = max($lastId, $pedidoId);
            }

            if (count($rows) < $chunkSize) {
                break;
            }
        }

        return array_keys($numbersMap);
    }

    // -------------------------------------------------------------------------
    // Bitset compacto para dedup de números gerados
    // Usa ~1.25 MB para 10M números (vs 144 MB de array PHP de strings)
    // -------------------------------------------------------------------------

    private const BS_CACHE_TTL    = 900;   // TTL Redis (segundos) — 15 min
    private const BS_FILE_TTL     = 86400; // TTL arquivo local (segundos) — 24h

    private function bsCacheKey(string $produtoId): string
    {
        return 'ng:bs:' . $this->resolveInstanceKey() . ':' . $produtoId;
    }

    /** Caminho do arquivo binário de bitset no filesystem (independente de Redis). */
    private function bsFilePath(string $produtoId): string
    {
        $dir = WRITEPATH . 'bitset';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $safe = preg_replace('/[^a-z0-9_]/i', '_', $this->resolveInstanceKey() . '_' . $produtoId);
        return $dir . '/ng_bs_' . $safe . '.bin';
    }

    private function bsFileLoad(string $produtoId, int $byteSize): ?string
    {
        $path = $this->bsFilePath($produtoId);
        if (!file_exists($path)) {
            return null;
        }
        // Ignora arquivo mais velho que BS_FILE_TTL (24h)
        if ((time() - filemtime($path)) > self::BS_FILE_TTL) {
            @unlink($path);
            return null;
        }
        $data = @file_get_contents($path);
        if ($data === false || strlen($data) !== $byteSize) {
            return null;
        }
        return $data;
    }

    private function bsFileSave(string $produtoId, string $bitset): void
    {
        $path = $this->bsFilePath($produtoId);
        $tmp  = $path . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $bitset) !== false) {
            @rename($tmp, $path); // rename é atômico no mesmo filesystem
        } else {
            @unlink($tmp);
        }
    }

    private function bsFileDelete(string $produtoId): void
    {
        $path = $this->bsFilePath($produtoId);
        if (file_exists($path)) {
            @unlink($path);
        }
    }

    /** Verifica se o número $n está marcado no bitset. */
    private function bsGet(string $bs, int $n): bool
    {
        $byte = $n >> 3;
        if ($byte >= strlen($bs)) {
            return false;
        }
        return (ord($bs[$byte]) & (1 << ($n & 7))) !== 0;
    }

    /** Marca o número $n no bitset (modifica por referência). */
    private function bsSet(string &$bs, int $n): void
    {
        $byte = $n >> 3;
        if ($byte < strlen($bs)) {
            $bs[$byte] = chr(ord($bs[$byte]) | (1 << ($n & 7)));
        }
    }

    /**
     * Carrega o bitset de números usados para o produto.
     * Hierarquia de cache: Redis → arquivo binário (filesystem) → banco (chunked).
     * O arquivo é totalmente independente do Redis: funciona mesmo com Redis desligado.
     *
     * IMPORTANTE sobre formato de string:
     * O bitset mapeia cada número ao seu índice inteiro ("0000010" → 10).
     * Esse mapeamento é bijection SOMENTE quando todos os números têm exatamente
     * `padLength` dígitos. Números com comprimento diferente são IGNORADOS para
     * não colapsar "010" com "0010" (que são números distintos de produtos distintos).
     */
    private function loadUsedBitset(string $produtoId, int $maxPossible): string
    {
        $padLength = strlen((string) ($maxPossible - 1));
        $byteSize  = (int) ceil($maxPossible / 8);
        $redisKey  = $this->bsCacheKey($produtoId);

        // --- 1. Arquivo binário local (fonte de verdade principal) ---------------
        // O arquivo é SEMPRE mantido atualizado pelos workers (escrita atômica via
        // rename). É mais confiável que o Redis como cache primário: o Redis pode ter
        // um snapshot antigo se o arquivo foi apagado externamente (rm -f) sem que a
        // chave Redis fosse removida, causando duplicações.
        //
        // HIERARQUIA INTENCIONAL: arquivo → build do DB
        // Redis é WRITE-ONLY: apenas recebe o bitset para acelerar outros processos
        // (ex. leitura em memória), mas nunca é lido como fonte primária.
        $fromFile = $this->bsFileLoad($produtoId, $byteSize);
        if ($fromFile !== null) {
            // Tenta promover para Redis (best-effort, só se escritas grandes suportadas)
            if (!$this->isRedisBigWriteDown()) {
                $redis = $this->getRedisClient();
                if ($redis !== null) {
                    try { $redis->set($redisKey, $fromFile, 'EX', self::BS_CACHE_TTL); }
                    catch (\Throwable $e) {
                        $this->redisMarkBigWriteUnavailable();
                        log_message('info', '[GERADOR] Redis SET bitset falhou ao promover arquivo (bitset Redis desabilitado 5min): ' . $e->getMessage());
                    }
                }
            }
            return $fromFile;
        }

        // --- 2. Build do banco (chunked, baixo consumo de memória) ---------------
        // Arquivo não encontrado → rebuild autoritativo do DB.
        // NÃO lemos du Redis aqui: o Redis pode conter um snapshot desatualizado
        // (ex: gravado antes de alguns pedidos terem seus números gerados).
        // Fazer o build do DB garante que todos os pedidos com numeros != '' sejam
        // incluídos, independente do estado do Redis.
        $bs      = str_repeat("\0", $byteSize);
        $db      = \Config\Database::connect($this->dbGroup);
        $lastId  = 0;
        $chunkSz = 500;

        while (true) {
            $rows = $db->query("
                SELECT o.id AS pedido_id, o.numeros
                FROM `orders` o
                INNER JOIN `carrinho_itens` ci ON o.carrinhoId = ci.carrinhoId
                WHERE ci.produtoId = ?
                  AND o.id > ?
                  AND o.numeros IS NOT NULL
                  AND o.numeros != ''
                GROUP BY o.id
                ORDER BY o.id ASC
                LIMIT ?
            ", [$produtoId, $lastId, $chunkSz])->getResultArray();

            if (empty($rows)) {
                break;
            }

            foreach ($rows as $row) {
                foreach (explode(',', (string) $row['numeros']) as $numStr) {
                    $numStr = trim($numStr);
                    if ($numStr === '' || strlen($numStr) !== $padLength || !ctype_digit($numStr)) {
                        continue;
                    }
                    $idx = (int) $numStr;
                    if ($idx >= 0 && $idx < $maxPossible) {
                        $this->bsSet($bs, $idx);
                    }
                }
                $lastId = max($lastId, (int) $row['pedido_id']);
            }

            if (count($rows) < $chunkSz) {
                break;
            }
        }

        // Persiste em Redis (best-effort, só se suportado) e arquivo (garantido)
        if (!$this->isRedisBigWriteDown()) {
            $redis = $this->getRedisClient();
            if ($redis !== null) {
                try { $redis->set($redisKey, $bs, 'EX', self::BS_CACHE_TTL); }
                catch (\Throwable $e) {
                    $this->redisMarkBigWriteUnavailable();
                    log_message('info', '[GERADOR] Redis SET bitset falhou após build DB (bitset Redis desabilitado 5min): ' . $e->getMessage());
                }
            }
        }
        $this->bsFileSave($produtoId, $bs);

        return $bs;
    }

    /**
     * Persiste o bitset atualizado em Redis e no arquivo local.
     * O arquivo é independente do Redis: garante que o próximo processo não
     * precisa reconstruir do banco mesmo com Redis desligado.
     */
    private function storeBitset(string $produtoId, string $bitset): void
    {
        // Arquivo binário: sempre grava primeiro (independente do Redis)
        $this->bsFileSave($produtoId, $bitset);

        // Redis: best-effort, apenas se este ambiente suporta escritas grandes.
        // Se uma escrita grande já falhou (neste processo ou recentemente), pula Redis.
        if ($this->isRedisBigWriteDown()) {
            return;
        }
        $redis = $this->getRedisClient();
        if ($redis !== null) {
            try {
                $redis->set($this->bsCacheKey($produtoId), $bitset, 'EX', self::BS_CACHE_TTL);
            } catch (\Throwable $e) {
                // Escrita grande falhou: marca como indisponível para este processo + próximos 5min
                $this->redisMarkBigWriteUnavailable();
                log_message('info', '[GERADOR] storeBitset Redis falhou (arquivo OK, bitset via Redis desabilitado por 5min): ' . $e->getMessage());
            }
        }
    }

    private ?object $redisClient = null;
    private bool $redisUnavailable = false;
    /**
     * Flag por-processo: Redis falhou ao escrever valor grande (bitset).
     * Evita N tentativas redundantes de SET grande no mesmo processo (cada uma desperdiça 0.3s).
     * Ressetado em cada novo processo. Complementado pelo arquivo redis_bigwrite_down.flag.
     */
    private bool $redisBigWriteUnavailable = false;

    /** Marca Redis como indisponível para esta instância E para processos futuros (marker file). */
    private function redisMarkUnavailable(): void
    {
        $this->redisClient      = null;
        $this->redisUnavailable = true;
        $this->writeRedisDownMarker();
    }

    /** Marca que Redis não suporta escritas grandes neste ambiente (bitset).
     *  Não afeta o lock (que usa apenas ops pequenas). TTL=300s (5 min). */
    private function redisMarkBigWriteUnavailable(): void
    {
        $this->redisClient             = null; // soft reset: nova conexão para lock
        $this->redisBigWriteUnavailable = true;
        $dir = WRITEPATH . 'bitset';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents(WRITEPATH . 'bitset/redis_bigwrite_down.flag', time());
    }

    /** Verifica se escritas grandes de Redis estão marcadas como indisponíveis (< 300s). */
    private function isRedisBigWriteDown(): bool
    {
        if ($this->redisBigWriteUnavailable) {
            return true;
        }
        $path = WRITEPATH . 'bitset/redis_bigwrite_down.flag';
        if (!file_exists($path)) {
            return false;
        }
        $writtenAt = (int) @file_get_contents($path);
        if ($writtenAt === 0 || (time() - $writtenAt) > 300) {
            @unlink($path);
            return false;
        }
        $this->redisBigWriteUnavailable = true;
        return true;
    }

    /** Caminho do marcador de "Redis indisponível" — compartilhado entre processos via arquivo. */
    private function redisDownMarkerPath(): string
    {
        return WRITEPATH . 'bitset/redis_down.flag';
    }

    /** Escreve o marcador "Redis fora". TTL curto (30s) para permitir reconexão automática. */
    private function writeRedisDownMarker(): void
    {
        $dir = WRITEPATH . 'bitset';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($this->redisDownMarkerPath(), time());
    }

    /** Verifica se o marcador "Redis fora" está ativo (< 30s). */
    private function isRedisMarkedDown(): bool
    {
        $path = $this->redisDownMarkerPath();
        if (!file_exists($path)) {
            return false;
        }
        $writtenAt = (int) @file_get_contents($path);
        if ($writtenAt === 0 || (time() - $writtenAt) > 30) {
            @unlink($path);
            return false;
        }
        return true;
    }

    private function getRedisClient(): ?object
    {
        if ($this->redisUnavailable) {
            return null;
        }
        if ($this->redisClient !== null) {
            return $this->redisClient;
        }
        // Verificação inter-processo: se um worker recente já detectou Redis fora,
        // pula o TCP timeout e usa flock + arquivo diretamente.
        if ($this->isRedisMarkedDown()) {
            $this->redisUnavailable = true;
            return null;
        }
        if (!class_exists(\Predis\Client::class)) {
            $this->redisUnavailable = true;
            return null;
        }
        try {
            $host = env('REDIS_HOST', '127.0.0.1');
            $port = (int) env('REDIS_PORT', 6379);
            $pass = env('REDIS_PASSWORD')
                ?: env('PREDIS_PASSWORD')
                ?: (getenv('REDIS_PASSWORD') ?: null)
                ?: (getenv('PREDIS_PASSWORD') ?: null);

            // Timeout curto: não desperdiçar segundos por worker quando Redis está fora.
            // No Predis: 'timeout' = TCP connect timeout, 'read_write_timeout' = operações
            // 0.3s é suficiente para ops pequenas (ping/NX/DEL/GET-token).
            // Escritas grandes de bitset falham neste timeout em alguns ambientes (Docker macOS),
            // mas são tratadas como best-effort sem marcar Redis indisponível.
            $params = [
                'host'               => $host,
                'port'               => $port,
                'timeout'            => 0.5,   // Predis usa 'timeout' (não 'connect_timeout')
                'read_write_timeout' => 0.3,   // ops pequenas ok; SET de 1.25MB falha fast
                'password'           => $pass,
            ];

            $client = new \Predis\Client($params);
            $client->ping(); // valida conexão — máx 0.5s se Redis estiver fora
            $this->redisClient = $client;
            // Redis voltou: limpa o marcador de indisponibilidade se existir
            @unlink($this->redisDownMarkerPath());
            return $client;
        } catch (\Throwable $e) {
            log_message('warning', '[GERADOR] Redis indisponível, usando fallback arquivo/flock: ' . $e->getMessage());
            $this->redisMarkUnavailable();
            return null;
        }
    }

    // -------------------------------------------------------------------------
    // Suporte a prewarm (RacePrewarm)
    // -------------------------------------------------------------------------

    /**
     * Pré-aquece o bitset para um produto consultando o banco e persistindo em arquivo.
     * Usa a abordagem de bitset (chunked, ~1.25 MB) em vez de carregar todos os números
     * como array PHP (OOM para produtos com muitos pedidos).
     */
    public function warmUsedNumbersCache(string $produtoId): bool
    {
        $db  = \Config\Database::connect($this->dbGroup);
        $row = $db->query("SELECT qtd_numeros FROM produtos WHERE id = ?", [$produtoId])->getRow();

        if (!$row || (int) $row->qtd_numeros <= 0) {
            log_message('error', "[GERADOR/prewarm] Produto {$produtoId} não encontrado ou qtd_numeros inválido.");
            return false;
        }

        $maxPossible = (int) $row->qtd_numeros;

        // Força rebuild: apaga arquivo/Redis existente para que loadUsedBitset reconstrua do DB
        $this->bsFileDelete($produtoId);

        $redis = $this->getRedisClient();
        if ($redis !== null) {
            try { $redis->del($this->bsCacheKey($produtoId)); } catch (\Throwable $e) { /* ignora */ }
        }

        // Constrói bitset do DB (chunked, baixo consumo de memória) e persiste em arquivo
        $bs = $this->loadUsedBitset($produtoId, $maxPossible);

        return strlen($bs) > 0;
    }
}
