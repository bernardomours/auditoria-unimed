# -*- coding: utf-8 -*-
"""Testes do extrator de recursos. Montam PDFs de mentira (nomes inventados) com o mesmo desenho do demonstrativo da
Unimed: posições das colunas medidas no PDF real de 09/2026, mas nenhum dado de paciente.

    python -m unittest discover -s tools/recursos -v

Precisa de pdfplumber (o extrator) e de PyMuPDF (só aqui, para montar o PDF de teste): pip install pdfplumber pymupdf
"""
import sys
import tempfile
import unittest
from pathlib import Path

try:
    import pymupdf as fitz
except ImportError:  # pragma: no cover
    import fitz

sys.path.insert(0, str(Path(__file__).parent))
import extrair_recursos as ex  # noqa: E402

LARGURA, ALTURA, CORPO = 842, 595, 8
COLUNAS = {'conta': 298.5, 'guia': 347.5, 'qtd': 385, 'apr': 445.5, 'lib': 494.5, 'glo': 543.5, 'pro': 592.5}


def texto(pagina, x, y, s, centro=None):
    if centro is not None:
        x = centro - fitz.get_text_length(s, fontname='helv', fontsize=CORPO) / 2
    pagina.insert_text((x, y), s, fontname='helv', fontsize=CORPO)


def cabecalho_pagina(p, competencia='09/2026'):
    texto(p, 125, 40, 'OPS - Demonstrativo de Produção Geral Glosas - Prestadores')
    texto(p, 125, 62, 'Unimed Natal Sociedade e Cooperativa de Trabalho Médico')
    texto(p, 412, 62, f'Competência {competencia}')
    texto(p, 125, 72, 'Rua Exemplo, 100 - Centro - Natal/RN')


def cabecalho_tabela(p, y):
    # Cada cabeçalho de duas palavras vai numa só chamada: palavras coladas, sem espaço de verdade, o pdfplumber junta.
    for x, s in [(37, 'Data do'), (165, 'Item'), (289, 'Conta'), (340, 'Guia'), (378, 'Qtd.'), (403, 'Taxa'), (430, 'Vl Apresent'),
                 (479, 'Vl Liberado'), (528, 'Valor Glosa'), (580, 'Desconto/'), (698, 'Beneficiário')]:
        texto(p, x, y, s)
    texto(p, 42, y + 8, 'Item')
    texto(p, 586, y + 8, 'Prorata')


def linha_item(p, y, data, descricao, conta, guia, apr, lib, nome, qtd='1', glo='0,00', pro='0,00'):
    texto(p, 32, y, data)
    texto(p, 80, y, descricao)
    texto(p, 0, y, conta, centro=COLUNAS['conta'])
    texto(p, 0, y, guia, centro=COLUNAS['guia'])
    texto(p, 0, y, qtd, centro=COLUNAS['qtd'])
    for chave, valor in (('apr', apr), ('lib', lib), ('glo', glo), ('pro', pro)):
        if valor is not None:  # None = célula em branco no PDF
            texto(p, 0, y, valor, centro=COLUNAS[chave])
    texto(p, 626, y, nome)


def montar_pdf(destino: Path, *, com_recurso=True, resumo_itens=3, resumo_apr='136,00', resumo_lib='188,00', linha_estranha=False):
    doc = fitz.open()
    # O PyMuPDF invalida o objeto de uma página quando outra é inserida: cria as duas e só então escreve.
    doc.new_page(width=LARGURA, height=ALTURA)
    doc.new_page(width=LARGURA, height=ALTURA)
    p1, p2 = doc[0], doc[1]
    cabecalho_pagina(p1)
    texto(p1, 36, 95, '21000430 - MARTINS E LEAL PSICOLOGIA LTDA')
    texto(p1, 35, 115, '4429 itens   [PM] SP/SADT          Apresentado: 503.612,00   Liberado: 494.160,00   Glosa: 9.452,00')
    # Linhas do SP/SADT (acima do cabeçalho do recurso): têm data e guia e NÃO podem entrar no CSV.
    linha_item(p1, 145, '22/07/2026', '50005529 - PSICOLOGIA - ABA - SESSAO - CLINICA', '24997060', '19180731', '120,00', '120,00', 'PESSOA SADT UM')
    linha_item(p1, 160, '23/07/2026', '50005529 - PSICOLOGIA - ABA - SESSAO - CLINICA', '25015794', '19199980', '120,00', '120,00', 'PESSOA SADT DOIS')

    cabecalho_pagina(p2)
    if com_recurso:
        texto(p1, 35, 300, '3 itens   [PM] PG RECURSO DE GLOSAS          Apresentado: 136,00   Liberado: 188,00')
        cabecalho_tabela(p1, 325)
        linha_item(p1, 350, '27/04/2026', 'PSICOLOGIA - ABA - SESSAO - CLINICA', '22290489', '11111111', '0,00', '120,00', 'ANA EXEMPLO DE TESTE')
        linha_item(p1, 365, '27/04/2026', 'PSICOLOGIA- PSICOPEDAGOGIA - SESSAO', '22290544', '22222222', '136,00', '0,00', 'BRUNO MODELO FICTICIO')
        if linha_estranha:
            texto(p1, 626, 380, 'CONTINUACAO DO NOME')
            texto(p1, 0, 380, '999,00', centro=COLUNAS['lib'])
        linha_item(p2, 100, '28/04/2026', 'FONOAUDIOLOGIA EM LINGUAGEM - SESSAO', '22290509', '33333333', None, '68,00', 'CARLA INVENTADA SOUZA')
        texto(p2, 330, 130, 'Total(3)')
        texto(p2, 0, 130, '3', centro=COLUNAS['qtd'])
        texto(p2, 0, 130, '136,00', centro=COLUNAS['apr'])
        texto(p2, 0, 130, '188,00', centro=COLUNAS['lib'])
        texto(p2, 0, 130, '0,00', centro=COLUNAS['glo'])
        texto(p2, 0, 130, '0,00', centro=COLUNAS['pro'])
    texto(p2, 35, 170, 'RESUMO                         Quantidade   Valor Apresentado   Valor Liberado   Valor Glosa   Desconto/Prorata')
    texto(p2, 60, 190, '[PM] SP/SADT                      9.452,00      0,00')
    texto(p2, 300, 202, '4429 itens   503.612,00   494.160,00')
    if com_recurso:
        texto(p2, 60, 225, f'[PM] PG RECURSO DE GLOSAS        {resumo_itens} itens   {resumo_apr}   {resumo_lib}   0,00   0,00')
    texto(p2, 60, 250, 'Total         4432     503.748,00   494.348,00   9.452,00   0,00')
    texto(p2, 30, 520, 'Desenvolvido por Superintendência de TI')
    texto(p2, 760, 520, 'Página: 2/2')
    doc.save(str(destino))
    doc.close()


class ExtratorTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.dir = Path(self.tmp.name)
        self.addCleanup(self.tmp.cleanup)

    def pdf(self, nome='NAT_RELATORIO_CPLS_202609.PDF', **kw) -> Path:
        destino = self.dir / nome
        montar_pdf(destino, **kw)
        return destino

    def test_le_so_a_secao_de_recurso_com_todas_as_colunas(self):
        r = ex.extrair(self.pdf())
        self.assertEqual(('2026-09', '21000430', 'MARTINS E LEAL PSICOLOGIA LTDA'), (r.competencia, r.prestador_codigo, r.prestador_nome))
        self.assertEqual('PG RECURSO DE GLOSAS', r.secao)
        self.assertEqual(['11111111', '22222222', '33333333'], [i['guia'] for i in r.itens])  # as 2 linhas do SP/SADT ficaram de fora
        primeiro, segundo, terceiro = r.itens
        self.assertEqual('27/04/2026', primeiro['data'])
        self.assertEqual('PSICOLOGIA - ABA - SESSAO - CLINICA', primeiro['item'])
        self.assertEqual('22290489', primeiro['conta'])
        self.assertEqual(('0,00', '120,00'), (primeiro['apr'], primeiro['lib']))
        self.assertEqual('ANA EXEMPLO DE TESTE', primeiro['nome'])
        self.assertEqual(('136,00', '0,00'), (segundo['apr'], segundo['lib']))
        self.assertEqual('PSICOLOGIA- PSICOPEDAGOGIA - SESSAO', segundo['item'])  # grafia do PDF preservada

    def test_celula_em_branco_vale_zero_e_o_total_do_pdf_confirma(self):
        r = ex.extrair(self.pdf())
        self.assertEqual('0,00', r.itens[2]['apr'])
        self.assertEqual('68,00', r.itens[2]['lib'])
        self.assertTrue(any('33333333' in a and 'em branco' in a for a in r.avisos))
        self.assertEqual({'itens': 3, 'apr': 13600, 'lib': 18800, 'glo': 0, 'pro': 0}, r.totais_pdf)
        self.assertIn('bate com o cabeçalho da seção', r.conferencias[0])

    def test_pdf_sem_recurso_nao_tem_o_que_extrair(self):
        r = ex.extrair(self.pdf(com_recurso=False))
        self.assertIsNone(r.secao)
        self.assertEqual([], r.itens)
        self.assertEqual('2026-09', r.competencia)

    def test_nao_grava_quando_o_resumo_discorda_do_que_foi_lido(self):
        with self.assertRaisesRegex(ex.ErroExtracao, r'nada foi gravado.*itens: li 3, o RESUMO diz 4'):
            ex.extrair(self.pdf(resumo_itens=4))
        with self.assertRaisesRegex(ex.ErroExtracao, r'liberado: li R\$ 188,00, o RESUMO diz R\$ 190,00'):
            ex.extrair(self.pdf(resumo_lib='190,00'))

    def test_linha_com_valor_e_sem_data_e_erro_e_nao_silencio(self):
        with self.assertRaisesRegex(ex.ErroExtracao, 'linha com valores e sem data'):
            ex.extrair(self.pdf(linha_estranha=True))

    def test_arquivo_que_nao_e_o_demonstrativo(self):
        doc = fitz.open()
        p = doc.new_page(width=LARGURA, height=ALTURA)
        p.insert_text((50, 50), 'Qualquer outro documento', fontname='helv', fontsize=10)
        destino = self.dir / 'outro.pdf'
        doc.save(str(destino))
        with self.assertRaisesRegex(ex.ErroExtracao, 'não parece o «Demonstrativo'):
            ex.extrair(destino)

    def test_csv_gravado_com_o_cabecalho_esperado_pelo_sistema(self):
        pdf = self.pdf()
        r = ex.extrair(pdf)
        destino = self.dir / ex.nome_do_csv(r, pdf)
        self.assertEqual('NAT_RECURSOS_202609.csv', destino.name)
        ex.gravar_csv(r, destino)
        bruto = destino.read_bytes()
        self.assertTrue(bruto.startswith(b'\xef\xbb\xbf'))  # BOM: o Excel abre com acento certo
        linhas = bruto.decode('utf-8-sig').split('\r\n')
        self.assertEqual('Comp;Prestador;Secao;Dt item;Item;Conta;Guia;Qt item;Vl apresentado;Vl liberado;Vl glosa;Prorata;Nome', linhas[0])
        self.assertEqual('2026-09-01;21000430 - MARTINS E LEAL PSICOLOGIA LTDA;PG RECURSO DE GLOSAS;2026-04-27;PSICOLOGIA - ABA - SESSAO - CLINICA;22290489;11111111;1;0,00;120,00;0,00;0,00;ANA EXEMPLO DE TESTE', linhas[1])
        self.assertEqual(4, len([l for l in linhas if l]))

    def test_linha_de_comando_grava_e_devolve_codigos(self):
        bom = self.pdf()
        ruim = self.pdf('MOS_RELATORIO_CPLS_202609.PDF', resumo_itens=9)
        saida = self.dir / 'saida'
        self.assertEqual(0, ex.main([str(bom), '--saida', str(saida)]))
        self.assertTrue((saida / 'NAT_RECURSOS_202609.csv').is_file())
        self.assertEqual(2, ex.main([str(ruim), '--saida', str(saida)]))
        self.assertFalse((saida / 'MOS_RECURSOS_202609.csv').exists())  # nada gravado quando não bate
        self.assertEqual(1, ex.main([str(self.dir / 'nao-existe.pdf')]))


if __name__ == '__main__':
    unittest.main()
