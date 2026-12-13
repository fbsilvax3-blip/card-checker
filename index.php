<?php
// index.php
// Card Checker Pro - Stripe API Validator (Versão Final)

// CONFIGURAÇÃO
$api_key = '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';
$delay_ms = 100; // Delay entre requisições (ms)

// LÓGICA DE PROCESSAMENTO (API)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = $_POST['cards'] ?? '';
    $lines = array_filter(explode("\n", $input));
    $results = [];
    
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line)) continue;
        
        $parts = explode('|', $line);
        
        if (count($parts) === 3) {
            $parts[] = '';
        } elseif (count($parts) !== 4) {
            $results[] = ['input' => $line, 'status' => 'PARSE_ERROR', 'reason' => 'Formato inválido. Use: CC|MM|AAAA[|CVV]'];
            continue;
        }
        
        $cc = trim($parts[0]);
        $mes = (int)trim($parts[1]);
        $ano = (int)trim($parts[2]);
        $cvv = trim($parts[3]);
        
        // 1. Validação Luhn Local
        if (!luhn_check($cc)) {
            $results[] = ['input' => $line, 'status' => 'INVALID_LUHN', 'reason' => 'Falha no algoritmo de Luhn'];
            continue;
        }
        
        // 2. Validação de Data Local
        $current_month = (int)date('n');
        $current_year = (int)date('Y');
        
        if ($ano < $current_year || ($ano == $current_year && $mes < $current_month)) {
             $results[] = ['input' => $line, 'status' => 'EXPIRED', 'reason' => "Expirado ($mes/$ano)"];
             continue;
        }

        // 3. Chamada à API Stripe
        $response = check_stripe($api_key, $cc, $mes, $ano, $cvv);
        
        if ($response === false) {
            $results[] = ['input' => $line, 'status' => 'API_ERROR', 'reason' => 'Falha de conexão ou timeout'];
            continue;
        }
        
        $data = json_decode($response, true);
        
        // Verifica se é um PaymentMethod válido
        $is_live = isset($data['id']) && strpos($data['id'], 'pm_') !== false;
        
        if ($is_live) {
            $brand = $data['card']['brand'] ?? 'unknown';
            $last4 = $data['card']['last4'] ?? '****';
            $funding = $data['card']['funding'] ?? 'unknown';
            
            $results[] = [
                'input' => $line,
                'status' => 'LIVE',
                'reason' => "BRAND: $brand | LAST4: $last4 | FUNDING: $funding",
                'code' => 'SUCCESS'
            ];
        } else {
            $reason = 'Unknown Error';
            $code = 'UNKNOWN';
            
            if (isset($data['error'])) {
                $code = $data['error']['code'] ?? 'UNKNOWN';
                $reason = $data['error']['message'] ?? 'Erro genérico';
            } elseif (isset($data['errors'][0])) {
                $code = $data['errors'][0]['code'] ?? 'UNKNOWN';
                $reason = $data['errors'][0]['message'] ?? 'Erro de campo';
            }
            
            $status = 'DEAD';
            $code_lower = strtolower($code);

            if (strpos($code_lower, 'expired_card') !== false) {
                $status = 'EXPIRED';
            } elseif (strpos($code_lower, 'incorrect_cvc') !== false) {
                $status = 'WRONG_CVV';
            } elseif (strpos($code_lower, 'do_not_honor') !== false) {
                $status = 'DO_NOT_HONOR';
            } elseif (strpos($code_lower, 'insufficient_funds') !== false) {
                $status = 'NO_FUNDS';
            } elseif (strpos($code_lower, 'invalid_number') !== false) {
                $status = 'INVALID_NUMBER';
            } elseif (strpos($code_lower, 'unrecognized') !== false) {
                $status = 'UNRECOGNIZED';
            } elseif (strpos($code_lower, 'rate_limited') !== false) {
                $status = 'RATE_LIMITED';
            } elseif (strpos($code_lower, 'lost_or_stolen') !== false) {
                $status = 'LOST_STOLEN';
            } elseif (strpos($code_lower, 'pickup_card') !== false) {
                $status = 'PICKUP_CARD';
            } elseif (strpos($code_lower, 'call_issuer') !== false) {
                $status = 'CALL_ISSUER';
            } elseif (strpos($code_lower, 'parameter_unknown') !== false) {
                $status = 'PARAM_ERROR';
            } elseif (strpos($code_lower, 'invalid_request') !== false) {
                $status = 'INVALID_REQ';
            } elseif (strpos($code_lower, 'unsupported_publishable_key') !== false) {
                $status = 'KEY_ERROR';
            }
            
            // Se ainda for DEAD, mostra o código técnico no status
            if ($status === 'DEAD' && $code !== 'UNKNOWN') {
                $status = "DEAD:$code";
            }

            $results[] = [
                'input' => $line,
                'status' => $status,
                'reason' => $reason,
                'code' => $code
            ];
        }
        
        usleep($delay_ms * 1000); 
    }
    
    header('Content-Type: application/json');
    echo json_encode($results);
    exit;
}

// FUNÇÕES AUXILIARES PHP

function luhn_check($number) {
    $number = preg_replace('/\D/', '', $number);
    $sum = 0;
    $alternate = false;
    for ($i = strlen($number) - 1; $i >= 0; $i--) {
        $digit = (int)$number[$i];
        if ($alternate) {
            $digit *= 2;
            if ($digit > 9) {
                $digit -= 9;
            }
        }
        $sum += $digit;
        $alternate = !$alternate;
    }
    return ($sum % 10 === 0);
}

function check_stripe($key, $cc, $mes, $ano, $cvv) {
    // 1. Criar um PaymentIntent para obter um client_secret
    // Isso garante que a tokenização seja feita no contexto de uma transação,
    // evitando o erro 'unsupported_publishable_key_tokenization_surface'.
    
    $pi_payload = [
        'amount' => 100, // 1 centavo
        'currency' => 'usd',
        'capture_method' => 'manual',
        'payment_method_types[]' => 'card',
        'description' => 'Card Checker Validation'
    ];
    
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://api.stripe.com/v1/payment_intents',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($pi_payload),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/x-www-form-urlencoded',
            'User-Agent: CardChecker/1.0'
        ],
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5
    ]);
    
    $pi_response = curl_exec($ch);
    if (curl_errno($ch)) {
        return false;
    }
    curl_close($ch);
    
    $pi_data = json_decode($pi_response, true);
    
    if (!isset($pi_data['client_secret'])) {
        // Se não conseguiu criar o PI, retorna o erro do PI
        return $pi_response;
    }
    
    $client_secret = $pi_data['client_secret'];
    
    // 2. Criar o PaymentMethod usando o client_secret
    $ch = curl_init();
    $url = 'https://api.stripe.com/v1/payment_methods';
    
    $payload = [
        'type' => 'card',
        'billing_details[name]' => 'Card Checker',
        'billing_details[email]' => 'checker@example.com',
        'billing_details[address][line1]' => '123 Main St',
        'billing_details[address][city]' => 'New York',
        'billing_details[address][state]' => 'NY',
        'billing_details[address][country]' => 'US',
        'billing_details[address][postal_code]' => '10001',
        'card[number]' => $cc,
        'card[exp_month]' => $mes,
        'card[exp_year]' => $ano,
        'client_secret' => $client_secret
    ];
    
    // Adiciona CVV se não estiver vazio
    if (!empty($cvv)) {
        $payload['card[cvc]'] = $cvv;
    }

    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($payload),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/x-www-form-urlencoded',
            'User-Agent: CardChecker/1.0'
        ],
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5
    ]);

    $response = curl_exec($ch);
    if (curl_errno($ch)) {
        return false;
    }
    curl_close($ch);
    return $response;
}
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Card Checker Pro</title>
    <style>
        :root {
            --bg: #1e1e1e;
            --panel: #252526;
            --text: #d4d4d4;
            --accent: #007acc;
            --live: #00c853;
            --dead: #d50000;
            --warn: #ffab00;
            --err: #ff5252;
        }
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: var(--bg);
            color: var(--text);
            margin: 0;
            padding: 20px;
            display: flex;
            flex-direction: column;
            height: 100vh;
        }
        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            border-bottom: 1px solid #444;
            padding-bottom: 10px;
            flex-shrink: 0;
        }
        .stats {
            display: flex;
            gap: 15px;
        }
        .stat-box {
            background: var(--panel);
            padding: 5px 15px;
            border-radius: 5px;
            font-size: 0.9em;
            font-weight: bold;
        }
        .stat-live { color: var(--live); }
        .stat-dead { color: var(--dead); }
        .stat-expired { color: var(--warn); }
        
        .main-container {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            flex: 1;
            min-height: 0;
        }
        .pane {
            display: flex;
            flex-direction: column;
            background: var(--panel);
            border: 1px solid #333;
            border-radius: 8px;
            padding: 10px;
            min-height: 0;
        }
        .pane-header {
            font-size: 1.1em;
            margin-bottom: 10px;
            color: #fff;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-shrink: 0;
        }
        textarea {
            flex: 1;
            background: #1e1e1e;
            color: #0f0;
            font-family: monospace;
            border: 1px solid #444;
            padding: 10px;
            resize: none;
            border-radius: 4px;
            font-size: 12px;
            min-height: 0;
        }
        .controls {
            margin-top: 10px;
            display: flex;
            gap: 10px;
            flex-shrink: 0;
        }
        button {
            background: var(--accent);
            color: white;
            border: none;
            padding: 8px 15px;
            border-radius: 4px;
            cursor: pointer;
            font-weight: bold;
            transition: background 0.2s;
            font-size: 0.9em;
        }
        button:hover { background: #0056b3; }
        button:disabled { background: #555; cursor: not-allowed; }
        
        #results-container {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }
        #results {
            flex: 1;
            overflow-y: auto;
            background: #111;
            border: 1px solid #333;
            border-radius: 4px;
            padding: 10px;
            font-family: monospace;
            font-size: 12px;
            min-height: 0;
        }
        .result-row {
            padding: 4px 0;
            border-bottom: 1px solid #222;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .badge {
            padding: 2px 6px;
            border-radius: 3px;
            font-size: 0.8em;
            font-weight: bold;
            min-width: 110px;
            text-align: center;
            flex-shrink: 0;
            margin-left: 10px;
            word-break: break-all;
        }
        .bg-live { background: rgba(0, 200, 83, 0.2); color: var(--live); border: 1px solid var(--live); }
        .bg-dead { background: rgba(213, 0, 0, 0.2); color: var(--dead); border: 1px solid var(--dead); }
        .bg-expired { background: rgba(255, 171, 0, 0.2); color: var(--warn); border: 1px solid var(--warn); }
        .bg-error { background: rgba(255, 82, 82, 0.2); color: var(--err); border: 1px solid var(--err); }
        .bg-neutral { background: #333; color: #aaa; border: 1px solid #555; }
        
        .spinner {
            display: inline-block;
            width: 16px;
            height: 16px;
            border: 2px solid #fff;
            border-radius: 50%;
            border-top-color: transparent;
            animation: spin 1s linear infinite;
            vertical-align: middle;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
    </style>
</head>
<body>

<div class="header">
    <h2 style="margin:0; color:#fff;">🛡️ Card Checker Pro</h2>
    <div class="stats">
         <div class="stat-box">Total: <span id="stat-total">0</span></div>
        <div class="stat-box stat-live">Live: <span id="stat-live">0</span></div>
        <div class="stat-box stat-dead">Dead: <span id="stat-dead">0</span></div>
        <div class="stat-box stat-expired">Exp/CVV: <span id="stat-exp">0</span></div>
    </div>
</div>

<div class="main-container">
    <!-- Input Pane -->
    <div class="pane">
        <div class="pane-header">
            <span>Input List (CVV Opcional)</span>
            <button onclick="clearInput()" style="background: #555;">Limpar</button>
        </div>
        <textarea id="input-area" placeholder="Cole seus cartões aqui...&#10;Formato: 4242424242424242|12|2030 ou 4242424242424242|12|2030|123"></textarea>
        <div class="controls">
            <button id="btn-start" onclick="startCheck()">▶ Start Check</button>
        </div>
    </div>

    <!-- Output Pane -->
    <div class="pane">
        <div class="pane-header">
            <span>Resultados</span>
            <div style="display: flex; gap: 5px;">
                <button onclick="copyLive()" style="background: var(--live);">Copiar LIVEs</button>
                <span id="status-indicator" style="font-size: 0.9em; align-self: center;"></span>
            </div>
        </div>
        <div id="results-container">
            <div id="results">
                <div style="color:#666;">Aguardando input... Cole seus cartões no painel à esquerda e clique em Start.</div>
            </div>
        </div>
    </div>
</div>

<script>
    let liveCards = [];

    function clearInput() {
        document.getElementById('input-area').value = '';
        document.getElementById('results').innerHTML = '<div style="color:#666;">Aguardando input...</div>';
        liveCards = [];
        updateStats(0, 0, 0, 0);
    }

    function updateStats(total, live, dead, exp) {
        document.getElementById('stat-total').innerText = total;
        document.getElementById('stat-live').innerText = live;
        document.getElementById('stat-dead').innerText = dead;
        document.getElementById('stat-exp').innerText = exp;
    }

    async function startCheck() {
        const input = document.getElementById('input-area').value.trim();
        if (!input) {
            alert("Por favor, insira pelo menos um cartão.");
            return;
        }

        const btnStart = document.getElementById('btn-start');
        const statusIndicator = document.getElementById('status-indicator');
        const resultsDiv = document.getElementById('results');

        resultsDiv.innerHTML = '<div style="text-align:center; padding: 20px;"><span class="spinner"></span> Processando... Aguarde.</div>';
        btnStart.disabled = true;
        statusIndicator.innerHTML = '';
        liveCards = [];

        const totalLines = input.split('\n').filter(l => l.trim()).length;
        updateStats(totalLines, 0, 0, 0);

        try {
            const formData = new FormData();
            formData.append('cards', input);

            const response = await fetch(window.location.href, {
                method: 'POST',
                body: formData,
                headers: {
                    'Accept': 'application/json'
                }
            });

            if (!response.ok) {
                throw new Error(`HTTP error! status: ${response.status}`);
            }

            const data = await response.json();

            let html = '';
            let countLive = 0;
            let countDead = 0;
            let countExp = 0;
            let total = data.length;

            data.forEach(item => {
                let badgeClass = 'bg-neutral';
                let statusText = item.status;
                
                if (item.status === 'LIVE') {
                    badgeClass = 'bg-live';
                    countLive++;
                    liveCards.push(item.input);
                } else if (item.status === 'EXPIRED' || item.status === 'WRONG_CVV') {
                    badgeClass = 'bg-expired';
                    countExp++;
                } else if (item.status !== 'API_ERROR' && item.status !== 'PARSE_ERROR') {
                    badgeClass = 'bg-dead';
                    countDead++;
                } else {
                    badgeClass = 'bg-error';
                    countDead++;
                }

                const safeInput = item.input.replace(/</g, '&lt;').replace(/>/g, '&gt;');
                const safeReason = item.reason.replace(/</g, '&lt;').replace(/>/g, '&gt;');
                
                html += `
                    <div class="result-row">
                        <span style="flex:1; word-break: break-all;" title="${safeReason}">${safeInput}</span>
                        <span class="badge ${badgeClass}">${statusText}</span>
                    </div>
                `;
            });

            resultsDiv.innerHTML = html;
            updateStats(total, countLive, countDead, countExp);
            
            if (countLive === 0) {
                statusIndicator.innerHTML = '<span style="color:var(--dead);">Nenhum LIVE.</span>';
            } else {
                statusIndicator.innerHTML = `<span style="color:var(--live);">${countLive} LIVEs.</span>`;
            }

        } catch (err) {
            resultsDiv.innerHTML = `<div style="color:var(--err); padding: 10px;">Erro na comunicação com o servidor: ${err.message}</div>`;
            statusIndicator.innerHTML = '<span style="color:var(--err);">Erro.</span>';
        } finally {
            btnStart.disabled = false;
        }
    }

    function copyLive() {
        if (liveCards.length === 0) {
            alert("Não há cartões LIVE para copiar.");
            return;
        }
        const textToCopy = liveCards.join('\n');
        navigator.clipboard.writeText(textToCopy).then(() => {
            alert(`${liveCards.length} cartões LIVE copiados para a área de transferência!`);
        }).catch(err => {
            console.error('Falha ao copiar: ', err);
            const textArea = document.createElement("textarea");
            textArea.value = textToCopy;
            document.body.appendChild(textArea);
            textArea.select();
            document.execCommand('copy');
            document.body.removeChild(textArea);
            alert(`${liveCards.length} cartões LIVE copiados!`);
        });
    }
</script>

</body>
</html>
