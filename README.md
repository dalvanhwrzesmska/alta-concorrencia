# Alta concorrência: números únicos sem colisão

Código real de produção, escrito por mim do zero para um cliente (essa versão do sistema não é mais usada). Publiquei o arquivo como ele era, só removendo uma senha que estava escrita no código — o resto, estrutura, comentários e decisões, é o original.

## O problema

Muita gente comprando ao mesmo tempo e cada compra precisava receber números únicos, sem repetir nenhum e sem travar a fila. Do jeito simples, conferindo número por número no banco, a geração levava de 10 a 15 segundos — tempo demais com o cliente esperando na tela.

## Como resolvi

O arquivo é `app/Controllers/Website/NumberGenerator.php` (CodeIgniter 4). As peças principais:

- **Bitset em memória**: cada número vira 1 bit. Pra saber se um número já foi usado, é só olhar o bit dele, em vez de varrer lista ou consultar o banco toda hora. Um milhão de números ocupa 125 KB.
- **Lock por produto no Redis** (`SET NX` com TTL): só um processo gera números daquele produto por vez, então ninguém pega o mesmo número.
- **Fallback pra `flock`**: se o Redis cair no meio, o lock muda pra arquivo na hora, em vez de ficar tentando e deixar o pedido vazio.
- **Cache com revalidação**: os números usados ficam em cache e são conferidos de tempos em tempos contra o banco, que continua sendo a fonte da verdade.
- **Conexão de emergência pra liberar o lock**: se o Redis cair durante a geração, ele tenta uma conexão nova só pra soltar o lock, pra não travar os próximos pedidos até o TTL expirar.

## Resultado

A geração caiu de 10–15 segundos para alguns milissegundos — mais de 80% mais rápido — e sem colisão de números mesmo com muita compra simultânea.

## Sobre este repositório

É um recorte de produção: o controller depende de outras partes do sistema original (models, helper de hash, controller de pagamentos), que não estão aqui. Não é um projeto pra rodar isolado; é pra mostrar como eu resolvi um problema real de concorrência, com o código do jeito que foi pra produção.

— Dalvan Hoffmann Wrzesmska · [LinkedIn](https://www.linkedin.com/in/dalvanhw) · [freelacode.com.br](https://freelacode.com.br)
