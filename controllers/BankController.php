<?php
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Controller per la gestione di un conto bancario semplificato
 * Gestisce depositi, prelievi, saldo e conversioni di valuta
 */
class BankController
{
    // Connessione al database MySQL
    private $mysqli;

    /**
     * Costruttore - inizializza la connessione al database
     */
    public function __construct()
    {
        $this->mysqli = new MySQLi('localhost', 'root', '', 'banca');
        if ($this->mysqli->connect_error) {
            throw new RuntimeException('Database connection failed: ' . $this->mysqli->connect_error);
        }
        $this->mysqli->set_charset('utf8mb4');
    }

    /**
     * Helper per rispondere con JSON
     */
    private function json(Response $response, $data, int $status = 200): Response
    {
        $payload = json_encode($data, JSON_UNESCAPED_UNICODE);
        $response->getBody()->write($payload);
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }

    /**
     * Helper per rispondere con errore JSON
     */
    private function error(Response $response, string $message, int $status): Response
    {
        return $this->json($response, ['error' => $message], $status);
    }

    /**
     * Helper per parsare il body JSON della richiesta
     */
    private function parseJsonBody(Request $request): array
    {
        $body = (string)$request->getBody();
        $data = json_decode($body, true);
        return is_array($data) ? $data : [];
    }
    
    /**
     * Lista di tutti i conti bancari
     */
    public function accounts(Request $request, Response $response): Response
    {
        $stmt = $this->mysqli->prepare('SELECT id, owner_name, currency, created_at FROM accounts');
        $stmt->execute();
        $result = $stmt->get_result();
        $accounts = $result->fetch_all(MYSQLI_ASSOC) ?: [];

        return $this->json($response, ['accounts' => $accounts]);
    }

    /**
     * Trova un conto per ID
     */
    public function accountById(Request $request, Response $response, $args): Response
    {
        $accountId = (int)$args['id'];
        $account = $this->findAccountById($accountId);
        if (!$account) {
            return $this->error($response, 'Account not found', 404);
        }
        return $this->json($response, $account);
    }

    /**
     * Recupera i dettagli del conto per ID
     */
    private function findAccountById(int $accountId): ?array
    {
        $stmt = $this->mysqli->prepare(
            'SELECT id, owner_name, currency, created_at FROM accounts WHERE id = ?'
        );
        $stmt->bind_param('i', $accountId);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_assoc() ?: null;
    }

    /**
     * Calcola il saldo attuale del conto basato sulle transazioni
     */
    private function calculateBalance(int $accountId): float
    {
        $stmt = $this->mysqli->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN type = 'deposit' THEN amount ELSE 0 END), 0) -
                COALESCE(SUM(CASE WHEN type = 'withdrawal' THEN amount ELSE 0 END), 0) AS balance
             FROM transactions
             WHERE account_id = ?"
        );
        $stmt->bind_param('i', $accountId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        return (float)($row['balance'] ?? 0);
    }

    /**
     * Trova l'ID dell'ultima transazione del conto
     */
    private function lastTransactionId(int $accountId): ?int
    {
        $stmt = $this->mysqli->prepare(
            'SELECT id FROM transactions WHERE account_id = ? ORDER BY created_at DESC, id DESC LIMIT 1'
        );
        $stmt->bind_param('i', $accountId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        return $row ? (int)$row['id'] : null;
    }

    /**
     * GET /accounts/{id}/transactions - Lista tutte le transazioni del conto
     */
    public function listTransactions(Request $request, Response $response, $args): Response
    {
        $accountId = (int)$args['id'];

        // Verifica che il conto esista
        $account = $this->findAccountById($accountId);
        if (!$account) {
            return $this->error($response, 'Account not found', 404);
        }

        // Recupera tutte le transazioni ordinate per data
        $stmt = $this->mysqli->prepare(
            'SELECT id, account_id, type, amount, description, balance_after, created_at
             FROM transactions
             WHERE account_id = ?
             ORDER BY created_at ASC, id ASC'
        );
        $stmt->bind_param('i', $accountId);
        $stmt->execute();
        $result = $stmt->get_result();
        $transactions = $result->fetch_all(MYSQLI_ASSOC);

        return $this->json($response, ['account' => $account, 'transactions' => $transactions]);
    }

    /**
     * GET /accounts/{id}/transactions/{transactionId} - Dettagli di una singola transazione
     */
    public function getTransaction(Request $request, Response $response, $args): Response
    {
        $accountId = (int)$args['id'];
        $transactionId = (int)$args['transactionId'];

        // Verifica conto
        $account = $this->findAccountById($accountId);
        if (!$account) {
            return $this->error($response, 'Account not found', 404);
        }

        // Trova la transazione specifica
        $stmt = $this->mysqli->prepare(
            'SELECT id, account_id, type, amount, description, balance_after, created_at
             FROM transactions
             WHERE id = ? AND account_id = ?'
        );
        $stmt->bind_param('ii', $transactionId, $accountId);
        $stmt->execute();
        $result = $stmt->get_result();
        $transaction = $result->fetch_assoc();

        if (!$transaction) {
            return $this->error($response, 'Transaction not found', 404);
        }

        return $this->json($response, $transaction);
    }

    /**
     * POST /accounts/{id}/deposits - Crea un deposito
     */
    public function createDeposit(Request $request, Response $response, $args): Response
    {
        return $this->createTransaction($request, $response, (int)$args['id'], 'deposit');
    }

    /**
     * POST /accounts/{id}/withdrawals - Crea un prelievo
     */
    public function createWithdrawal(Request $request, Response $response, $args): Response
    {
        return $this->createTransaction($request, $response, (int)$args['id'], 'withdrawal');
    }

    /**
     * Logica comune per creare depositi o prelievi
     */
    private function createTransaction(Request $request, Response $response, int $accountId, string $type): Response
    {
        // Verifica conto
        $account = $this->findAccountById($accountId);
        if (!$account) {
            return $this->error($response, 'Account not found', 404);
        }

        // Parsa i dati JSON
        $data = $this->parseJsonBody($request);
        $amount = $data['amount'] ?? null;
        $description = trim((string)($data['description'] ?? ''));

        // Validazioni
        if ($amount === null || !is_numeric($amount)) {
            return $this->error($response, 'Missing or invalid amount', 400);
        }
        $amount = (float)$amount;
        if ($amount <= 0) {
            return $this->error($response, 'Amount must be greater than zero', 422);
        }
        if ($description === '') {
            return $this->error($response, 'Missing description', 400);
        }

        // Calcola nuovo saldo
        $currentBalance = $this->calculateBalance($accountId);
        $newBalance = $currentBalance + ($type === 'deposit' ? $amount : -$amount);

        // Per i prelievi, verifica che ci sia abbastanza saldo
        if ($type === 'withdrawal' && $newBalance < 0) {
            return $this->error($response, 'Withdrawal exceeds available balance', 422);
        }

        // Salva la transazione
        $stmt = $this->mysqli->prepare(
            'INSERT INTO transactions (account_id, type, amount, description, balance_after)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('isdsi', $accountId, $type, $amount, $description, $newBalance);
        if (!$stmt->execute()) {
            return $this->error($response, 'Unable to save transaction', 500);
        }

        $transactionId = $stmt->insert_id;

        // Risposta con i dettagli della transazione creata
        $responseData = [
            'id' => $transactionId,
            'account_id' => $accountId,
            'type' => $type,
            'amount' => round($amount, 2),
            'description' => $description,
            'balance_after' => round($newBalance, 2),
            'created_at' => date('Y-m-d H:i:s'),
        ];

        return $this->json($response, $responseData, 201);
    }

    /**
     * PUT /accounts/{id}/transactions/{transactionId} - Modifica descrizione transazione
     */
    public function updateTransaction(Request $request, Response $response, $args): Response
    {
        $accountId = (int)$args['id'];
        $transactionId = (int)$args['transactionId'];

        // Verifica conto
        $account = $this->findAccountById($accountId);
        if (!$account) {
            return $this->error($response, 'Account not found', 404);
        }

        // Parsa descrizione
        $data = $this->parseJsonBody($request);
        $description = trim((string)($data['description'] ?? ''));
        if ($description === '') {
            return $this->error($response, 'Missing description', 400);
        }

        // Aggiorna descrizione
        $stmt = $this->mysqli->prepare(
            'UPDATE transactions SET description = ? WHERE id = ? AND account_id = ?'
        );
        $stmt->bind_param('sii', $description, $transactionId, $accountId);
        $stmt->execute();

        // Verifica se la transazione esisteva
        if ($stmt->affected_rows === 0) {
            $check = $this->mysqli->prepare('SELECT id FROM transactions WHERE id = ? AND account_id = ?');
            $check->bind_param('ii', $transactionId, $accountId);
            $check->execute();
            if ($check->get_result()->fetch_assoc() === null) {
                return $this->error($response, 'Transaction not found', 404);
            }
        }

        return $this->json($response, ['message' => 'Transaction updated']);
    }

    /**
     * DELETE /accounts/{id}/transactions/{transactionId} - Elimina l'ultima transazione
     */
    public function deleteTransaction(Request $request, Response $response, $args): Response
    {
        $accountId = (int)$args['id'];
        $transactionId = (int)$args['transactionId'];

        // Verifica conto
        $account = $this->findAccountById($accountId);
        if (!$account) {
            return $this->error($response, 'Account not found', 404);
        }

        // Verifica che la transazione esista
        $stmt = $this->mysqli->prepare('SELECT id FROM transactions WHERE id = ? AND account_id = ?');
        $stmt->bind_param('ii', $transactionId, $accountId);
        $stmt->execute();
        $result = $stmt->get_result();
        if (!$result->fetch_assoc()) {
            return $this->error($response, 'Transaction not found', 404);
        }

        // Solo l'ultima transazione può essere eliminata
        $lastId = $this->lastTransactionId($accountId);
        if ($lastId !== $transactionId) {
            return $this->error($response, 'Only the last transaction can be deleted', 422);
        }

        // Elimina la transazione
        $stmt = $this->mysqli->prepare('DELETE FROM transactions WHERE id = ? AND account_id = ?');
        $stmt->bind_param('ii', $transactionId, $accountId);
        $stmt->execute();

        return $this->json($response, ['message' => 'Transaction deleted']);
    }

    /**
     * GET /accounts/{id}/balance - Restituisce il saldo attuale
     */
    public function getBalance(Request $request, Response $response, $args): Response
    {
        $accountId = (int)$args['id'];

        // Verifica conto
        $account = $this->findAccountById($accountId);
        if (!$account) {
            return $this->error($response, 'Account not found', 404);
        }

        $balance = $this->calculateBalance($accountId);
        return $this->json($response, [
            'account_id' => $accountId,
            'currency' => $account['currency'],
            'balance' => round($balance, 2),
        ]);
    }

    /**
     * GET /accounts/{id}/balance/convert/fiat?to=USD - Converte saldo in valuta fiat
     */
    public function convertFiat(Request $request, Response $response, $args): Response
    {
        $accountId = (int)$args['id'];
        $params = $request->getQueryParams();
        $to = strtoupper(trim((string)($params['to'] ?? '')));

        if ($to === '') {
            return $this->error($response, 'Missing target currency', 400);
        }

        // Verifica conto
        $account = $this->findAccountById($accountId);
        if (!$account) {
            return $this->error($response, 'Account not found', 404);
        }

        $from = strtoupper($account['currency']);
        $balance = $this->calculateBalance($accountId);

        // Se stessa valuta, tasso 1:1
        if ($to === $from) {
            return $this->json($response, [
                'account_id' => $accountId,
                'provider' => 'Frankfurter',
                'conversion_type' => 'fiat',
                'from_currency' => $from,
                'to_currency' => $to,
                'original_balance' => round($balance, 2),
                'rate' => 1.0,
                'converted_balance' => round($balance, 2),
                'date' => date('Y-m-d'),
            ]);
        }

        // Chiama API Frankfurter per tasso di cambio
        $rateData = $this->fetchFrankfurterRate($from, $to);
        if ($rateData === null) {
            return $this->error($response, 'Unable to retrieve exchange rate from Frankfurter', 502);
        }
        if (!isset($rateData['rate'])) {
            return $this->error($response, 'Target currency not supported', 400);
        }

        $rate = (float)$rateData['rate'];
        $converted = round($balance * $rate, 2);

        return $this->json($response, [
            'account_id' => $accountId,
            'provider' => 'Frankfurter',
            'conversion_type' => 'fiat',
            'from_currency' => $from,
            'to_currency' => $to,
            'original_balance' => round($balance, 2),
            'rate' => $rate,
            'converted_balance' => $converted,
            'date' => $rateData['date'] ?? null,
        ]);
    }

    /**
     * GET /accounts/{id}/balance/convert/crypto?to=BTC - Converte saldo in criptovaluta
     */
    public function convertCrypto(Request $request, Response $response, $args): Response
    {
        $accountId = (int)$args['id'];
        $params = $request->getQueryParams();
        $toCrypto = strtoupper(trim((string)($params['to'] ?? '')));

        if ($toCrypto === '') {
            return $this->error($response, 'Missing target crypto', 400);
        }

        // Verifica conto
        $account = $this->findAccountById($accountId);
        if (!$account) {
            return $this->error($response, 'Account not found', 404);
        }

        $fromCurrency = strtoupper($account['currency']);
        $balance = $this->calculateBalance($accountId);
        $symbol = $toCrypto . $fromCurrency; // Es: BTCEUR

        // Verifica che il mercato Binance esista
        $marketInfo = $this->fetchBinanceMarket($symbol);
        if ($marketInfo === null) {
            return $this->error($response, 'Unable to retrieve Binance market information', 502);
        }
        if (empty($marketInfo['symbols'])) {
            return $this->error($response, 'Crypto market symbol not supported', 400);
        }

        $symbolInfo = $marketInfo['symbols'][0];
        if (strtoupper($symbolInfo['status'] ?? '') !== 'TRADING') {
            return $this->error($response, 'Binance market symbol is not tradable', 422);
        }

        // Recupera prezzo corrente
        $priceData = $this->fetchBinancePrice($symbol);
        if ($priceData === null) {
            return $this->error($response, 'Unable to retrieve Binance price', 502);
        }

        $price = (float)($priceData['price'] ?? 0);
        if ($price <= 0) {
            return $this->error($response, 'Invalid Binance price', 502);
        }

        // Calcola quantità di crypto: saldo / prezzo
        $convertedAmount = round($balance / $price, 8);

        return $this->json($response, [
            'account_id' => $accountId,
            'provider' => 'Binance',
            'conversion_type' => 'crypto',
            'from_currency' => $fromCurrency,
            'to_crypto' => $toCrypto,
            'market_symbol' => $symbol,
            'original_balance' => round($balance, 2),
            'price' => $price,
            'converted_amount' => $convertedAmount,
            'date' => date('Y-m-d'),
        ]);
    }

    /**
     * Chiama API Frankfurter per tasso di cambio
     */
    private function fetchFrankfurterRate(string $from, string $to): ?array
    {
        $url = "https://api.frankfurter.dev/v1/latest?base={$from}&symbols={$to}";
        $json = @file_get_contents($url);
        if ($json === false) {
            return null;
        }

        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }

        if (!isset($data['rates'][$to])) {
            return ['date' => $data['date'] ?? null];
        }

        return [
            'rate' => (float)$data['rates'][$to],
            'date' => $data['date'] ?? null,
        ];
    }

    /**
     * Chiama API Binance per info mercato
     */
    private function fetchBinanceMarket(string $symbol): ?array
    {
        $url = "https://api.binance.com/api/v3/exchangeInfo?symbol={$symbol}";
        $json = @file_get_contents($url);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Chiama API Binance per prezzo corrente
     */
    private function fetchBinancePrice(string $symbol): ?array
    {
        $url = "https://api.binance.com/api/v3/ticker/price?symbol={$symbol}";
        $json = @file_get_contents($url);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    /**
     * GET /currencies/fiat - Lista le valute fiat supportate
     */
    public function getFiatCurrencies(Request $request, Response $response): Response
    {
        $list = [
            ['code' => 'EUR', 'name' => 'Euro'],
            ['code' => 'USD', 'name' => 'US Dollar'],
            ['code' => 'GBP', 'name' => 'British Pound'],
            ['code' => 'JPY', 'name' => 'Japanese Yen'],
        ];
        return $this->json($response, $list);
    }

    /**
     * GET /currencies/crypto - Lista le criptovalute supportate
     */
    public function getCryptoCurrencies(Request $request, Response $response): Response
    {
        $list = [
            ['code' => 'BTC', 'name' => 'Bitcoin'],
            ['code' => 'ETH', 'name' => 'Ethereum'],
            ['code' => 'LTC', 'name' => 'Litecoin'],
        ];
        return $this->json($response, $list);
    }
}
