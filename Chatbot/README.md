# Chatbot com Gemini

## Configuração PHP (sem Node.js)

1. Copie `gemini.local.php.example` para `gemini.local.php` e configure sua chave da API Gemini. Esse arquivo é bloqueado para acesso direto pelo Apache.
2. Crie `database.local.php` com base em `database.local.php.example`, preenchendo os dados do MySQL. A conexão é usada diretamente pelo PHP para buscar dados operacionais.
3. Publique os arquivos PHP, `.htaccess` e imagens do chatbot no cPanel. Habilite a extensão PHP cURL e conexões HTTPS de saída para `generativelanguage.googleapis.com`.
4. A página do chatbot fica em `/dashboard/chatbot/` e só pode ser acessada por administradores.

A chave é usada somente pelo servidor e não é enviada ao navegador. Para priorizar baixa latência, o padrão é `gemini-3.5-flash-lite`, com thinking `minimal`; `gemini-3.6-flash` é usado como fallback se o modelo principal retornar 429 ou 503. Também é possível definir `GEMINI_API_KEY`, `GEMINI_MODEL` e `GEMINI_FALLBACK_MODEL` como variáveis de ambiente do PHP.

As respostas chegam em fluxo (streamGenerateContent): o texto aparece na tela conforme o Gemini gera. O endpoint não registra o conteúdo das conversas.

O endpoint só consulta o banco quando a pergunta fala de sensores, setores ou alertas: envia a leitura mais recente de cada sensor por setor (com a situação calculada pelos limites de config/alertas.php) e os últimos alertas. Usa a mesma conexão do site (config/conexao.php) e nunca lê senhas. Essa busca é feita pelo PHP antes da chamada ao Gemini e não depende do nível de thinking. Se o banco estiver fora do ar, a Beea responde sem os dados.

O Flash-Lite é otimizado para baixa latência, mas o tempo real também depende da conexão do servidor, da resposta da API e da consulta ao banco; não é possível garantir uma média fixa de 10 segundos. Timeouts agora são registrados e apresentados separadamente de falhas de conexão.

Os arquivos legados `server.js`, `index.html` e `style.css` foram preservados porque têm alterações locais não commitadas. O painel PHP não os utiliza; a interface atual está em `controllers/painel.php` e `public/assets/css/styleP.css`.

## Personalidade do assistente

A personalidade é enviada pelo próprio endpoint PHP como instrução de sistema. Para ajustar o tom, edite `$systemInstruction` em `chatbot-api.php`.
