# Banco de dados - Balcon

O site usa o banco **balcon** (MySQL). Ele começa vazio: só as tabelas, sem nenhum cliente, produto ou venda.

## Como funciona
- Não precisa importar nada. Na primeira vez que o sistema abre, ele cria sozinho o banco `balcon_painel`.
- Painel do dono: `http://localhost/balcon/dono/` (login inicial `dono` / `dono123`; troque em "Minha senha").
- Cada usuário criado no painel ganha um banco novo (`balcon_<nome>`) com as tabelas de `balcon.sql`, vazio.
- Os usuários entram em `http://localhost/balcon/` e caem direto no banco deles.
- Dados do MySQL (servidor, usuário e senha): `config/conexao.php`.
- `balcon.sql` é o modelo do banco vazio. Também pode ser importado à mão no phpMyAdmin, se quiser um banco "balcon" avulso.

## Otimização (opcional)
`otimizacao.sql` cria índices e ajusta o tipo de CODIGO_VENDA nas tabelas filhas. O `balcon.sql` já vem com isso, então não precisa rodar.

## Regras seguidas ao gravar
- Excluir produto/cliente = STATUS 'Cancelado' (nada é apagado).
- Venda: TOTAL = VALOR - DESCONTO; o frete fica fora do total.
- Só vendas 'Finalizado' entram nos totais.
- Venda baixa o estoque (QUANT) do produto na mesma transação.
- Cartão de crédito vence em 30 dias, débito em 2.
