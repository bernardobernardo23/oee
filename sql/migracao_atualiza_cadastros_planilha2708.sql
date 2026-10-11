-- ============================================================
-- IMPORTAÇÃO DE CADASTROS POR PLANILHA -- PASSA A ATUALIZAR
-- ============================================================
-- Antes: código já existente na planilha (SB1, tirada todo mês) era
-- sempre ignorado. Isso perdia mudança de descrição de mês pra mês
-- (ex: item 1 "MACA" virar "MACA DO AMOR"). Agora o código existente
-- tem a descrição (e, pra insumo, o subtipo inferido) atualizada
-- quando muda -- por isso duas categorias novas no log e duas colunas
-- novas de contagem no cabeçalho da importação.
-- ============================================================

ALTER TABLE `importacoes_log_itens`
  MODIFY `categoria` ENUM(
    'DUPLICADO_PRODUTO',
    'DUPLICADO_COMPONENTE',
    'TIPO_NAO_TRATADO',
    'LINHA_INVALIDA',
    'ATUALIZADO_PRODUTO',
    'ATUALIZADO_COMPONENTE'
  ) NOT NULL;

ALTER TABLE `importacoes_log`
  ADD COLUMN `total_produtos_atualizados` int(11) NOT NULL DEFAULT 0 AFTER `total_produtos_inseridos`,
  ADD COLUMN `total_componentes_atualizados` int(11) NOT NULL DEFAULT 0 AFTER `total_componentes_inseridos`;
