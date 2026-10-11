-- ============================================================
-- MIGRAÇÃO FALTANTE: coluna `atualizado_em` em ordens_producao
-- ============================================================
-- O mecanismo de "atualização sem F5" do programacao_pcp.php (o
-- endpoint pcp_checar_atualizacoes.php, a assinatura inicial, o
-- polling em JS com detecção de "usuário ocupado") já estava todo
-- construído e esperando por essa coluna -- só a migração nunca
-- tinha sido entregue. Sem essa coluna, a query quebra, o endpoint
-- cai no catch e devolve {ok:false}, e o polling nunca detecta nada.
--
-- ON UPDATE CURRENT_TIMESTAMP faz o próprio MySQL atualizar esse
-- campo sozinho toda vez que a linha muda (status, reprogramação,
-- etc) -- não precisa tocar em nenhum UPDATE já existente no
-- sistema pra isso funcionar.
-- ============================================================

ALTER TABLE `ordens_producao`
  ADD COLUMN `atualizado_em` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    COMMENT 'Atualizado automaticamente pelo MySQL a cada mudança na linha -- alimenta o polling de "há atualizações" do PCP'
    AFTER `data_criado`;
