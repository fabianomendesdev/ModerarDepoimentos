<?php

/**
 * Carrega as variáveis de ambiente a partir de um arquivo .env e as define nas superglobais $_ENV e $_SERVER.
 * Retorna true se o arquivo foi carregado com sucesso, ou false se o arquivo não existe. O formato do arquivo deve ser "NOME=VALOR", uma variável por linha, e pode conter comentários iniciados com "#".
 */
function loadEnv(string $path): bool
{
    if (!file_exists($path)) {
        return false;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) {
            continue;
        }

        list($name, $value) = explode('=', $line, 2);
        
        $name = trim($name);

        $value = trim($value);
        $value = trim($value, '"\'');

        putenv(sprintf('%s=%s', $name, $value));
        $_ENV[$name]    = $value;
        $_SERVER[$name] = $value;
    }

    return true;
}

/**
 * Estabelece uma conexão PDO usando as variáveis de ambiente definidas no arquivo .env.
 * Retorna a instância PDO ou encerra o script em caso de falha.
 */
function PDOConnect(): \PDO
{
    if (!loadEnv(__DIR__ . '/.env')) {
        die("Failed to load environment variables.");
    }

    $connection = $_ENV['DB_CONNECTION'] ?? 'mysql';
    $host       = $_ENV['DB_HOST'] ?? 'localhost';
    $port       = $_ENV['DB_PORT'] ?? '3306';
    $db         = $_ENV['DB_DATABASE'] ?? 'testdb';
    $username   = $_ENV['DB_USERNAME'] ?? 'root';
    $password   = $_ENV['DB_PASSWORD'] ?? 'root';

    try {
        $pdo = new PDO("$connection:host=$host;port=$port;dbname=$db", $username, $password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    } catch (PDOException $e) {
        die("Connection failed: " . $e->getMessage());
    }
}

try {
    $pdo = PDOConnect();

    $stmt = $pdo->prepare("SELECT * FROM tb_depoimentos WHERE exibir = :exibir");
    $stmt->bindValue(':exibir', false, PDO::PARAM_BOOL);

    if (!$stmt->execute()) {
        die("Failed to execute query.");
    }

    $depoimentos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($depoimentos === false) {
        die("Failed to fetch results.");
    }

    if (!loadEnv(__DIR__ . '/.env')) {
        die("Failed to load environment variables.");
    }

    $geminiApiUrl = $_ENV['GEMINI_API_URL'] ?? '';
    $geminiApiVersion = $_ENV['GEMINI_API_VERSION'] ?? 'v1beta';
    $geminiApiKey = $_ENV['GEMINI_API_KEY'] ?? '';

    $urlgemini = "{$geminiApiUrl}/{$geminiApiVersion}/models/gemini-2.5-flash:generateContent?key={$geminiApiKey}";
    $marcadorInvisivel = "\xE2\x80\x8B";

    foreach ($depoimentos as $depoimento) {
        $id            = $depoimento['id']    ?? 0;
        $textoOriginal = $depoimento['texto'] ?? '';
        $nota          = (int)($depoimento['nota'] ?? 5);

        // Ignora depoimentos que já passaram pelo processo (marcados com o marcador invisível)
        if (str_contains($textoOriginal, $marcadorInvisivel)) {
            continue;
        }

        // Aguarda 200 milissegundos
        usleep(200000);

        // PROMPT
        $prompt = "Analise o depoimento enviado por um usuário considerando o texto e a nota (de 1 a 5) fornecida.
    
            Dados do Usuário:
            - Nota dada: $nota de 5
            - Texto: \"$textoOriginal\"
            
            Regras de Classificação (Siga estritamente):
            1. Se o texto contiver ofensas, xingamentos, discursos de ódio ou tentar difamar/depreciar o site de forma destrutiva, classifique como 'rejeitado'.
            2. Se a nota for igual ou menor que 3 (1, 2 ou 3), classifique como 'erro' ou 'duvida' (dependendo do teor do texto), NUNCA como 'feedback', mesmo que o texto pareça neutro.
            3. Classifique como 'feedback' APENAS se a nota for 4 ou 5 E o texto for um elogio construtivo ou neutro/positivo.
            4. Se for 'feedback', melhore sutilmente o texto (corrija pontuação, erros ortográficos, ex: 'bom' vira 'Bom!').
            
            Categorias possíveis para sua resposta:
            - 'feedback': Depoimentos bons para exibir publicamente.
            - 'duvida': Perguntas ou dificuldades do usuário.
            - 'erro': Falhas no sistema ou reclamações legítimas (com nota baixa).
            - 'rejeitado': Conteúdo ofensivo, difamatório ou impróprio.

            Responda EXCLUSIVAMENTE um objeto JSON válido com as chaves 'categoria' e 'texto_ajustado'. Não adicione formatação markdown (como ```json) ou qualquer outro texto.";
        // FIM PROMPT

        // Requisição para a API Gemini
        $data = [
            "contents" => [
                ["parts" => [["text" => $prompt]]]
            ]
        ];

        $ch = curl_init($urlgemini);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_SSL_VERIFYPEER => false
        ]);
        
        $response = curl_exec($ch);
        // FIM Requisição para a API Gemini

        if ($response === false) {
            die("Erro no cURL: " . curl_error($ch));
        }

        if ($response) {
            $resultadoApi = json_decode($response, true);

            if ($error = $resultadoApi['error'] ?? null) {
                $code = (int) ($error['code'] ?? 0);

                $errorMessage = match ($code) {
                    400 => "Erro 400: Requisição inválida. Verifique a estrutura do seu JSON.\n",
                    403 => "Erro 403: Chave de API inválida, expirada ou sem permissão.\n",
                    429 => "Erro 429: Limite de requisições atingido. Reduza o ritmo ou espere um pouco.\n",
                    500, 503 => "Erro {$code}: O servidor do Google falhou ou está sobrecarregado. Tente de novo.\n",
                    default => "Erro {$code}: " . ($error['message'] ?? 'Erro desconhecido na API.') . "\n"
                };

                echo $errorMessage;
                $date = date('Y-m-d H:i:s');
                file_put_contents('moderardepoimentos.log', "[$date] $errorMessage", FILE_APPEND);
                die();
            }

            $textoRespostaIa = $resultadoApi['candidates'][0]['content']['parts'][0]['text'] ?? '';
            $textoRespostaIa = trim(str_replace(['```json', '```'], '', $textoRespostaIa));
            $dadosIa         = json_decode($textoRespostaIa, true);

            if ($dadosIa) {
                $categoria     = $dadosIa['categoria'] ?? 'duvida';
                $textoAjustado = ($dadosIa['texto_ajustado'] ?? $textoOriginal) . $marcadorInvisivel;

                if ($categoria === 'feedback') {
                    $update = $pdo->prepare("UPDATE tb_depoimentos SET texto = :texto, exibir = 1 WHERE id = :id");
                    $update->bindValue(':texto', $textoAjustado, PDO::PARAM_STR);
                    $update->bindValue(':id', $id, PDO::PARAM_INT);
                    $update->execute();
                } else {
                    if ($categoria !== 'rejeitado') {
                        $nomeArquivo = ($categoria === 'erro') ? 'erros_sistema.txt' : 'duvidas_usuarios.txt';
                        $logMensagem = "[" . date('Y-m-d H:i:s') . "] ID: $id | Texto: $textoOriginal" . PHP_EOL;
                        file_put_contents($nomeArquivo, $logMensagem, FILE_APPEND);
                    }

                    $update = $pdo->prepare("UPDATE tb_depoimentos SET texto = :texto WHERE id = :id");
                    $update->bindValue(':texto', $textoAjustado, PDO::PARAM_STR);
                    $update->bindValue(':id', $id, PDO::PARAM_INT);
                    $update->execute();
                }
            }
        }
    }
} catch (Exception $e) {
    die("Error: " . $e->getMessage());
}