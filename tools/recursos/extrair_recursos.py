#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Extrai a seção «[PM] PG RECURSO DE GLOSAS» do PDF do demonstrativo da Unimed e grava um CSV.

Por quê: o demonstrativo em PDF («OPS - Demonstrativo de Produção Geral Glosas - Prestadores») tem duas seções:
SP/SADT (os atendimentos do ciclo) e, quando há, PG RECURSO DE GLOSAS (recursos de glosas de meses anteriores que a
Unimed pagou agora). O .xls original e o CSV do pipeline do Drive só trazem a primeira: o pagamento dos recursos
está só no PDF. Este script lê a segunda e entrega um CSV que a tela «Conferência de Pagamentos» importa.

Como: o PDF é lido pelas COORDENADAS das palavras (pdfplumber), não pelo texto corrido. Pelo texto, a coluna do
beneficiário saía deslocada; pelas coordenadas cada linha da tabela é uma linha de verdade. Só as últimas páginas
são lidas (a seção fica no fim, antes do RESUMO), então um PDF de 170 páginas leva poucos segundos.

Garantia: o CSV só é gravado se o que foi lido bater, ao centavo, com o que o PDF diz de si mesmo: o cabeçalho da
seção («N itens ... Apresentado ... Liberado ...»), a linha «Total(N)» e o RESUMO do fim do relatório. Se não bater,
nada é gravado e o código de saída é 2.

Uso:
    python extrair_recursos.py ARQUIVO.pdf [OUTRO.pdf | PASTA ...] [--saida PASTA]

Dependência: pip install pdfplumber
"""
from __future__ import annotations

import argparse
import csv
import re
import sys
from dataclasses import dataclass, field
from pathlib import Path

try:
    import pdfplumber
except ImportError:  # pragma: no cover - mensagem amigável quando falta a biblioteca
    pdfplumber = None

TOLERANCIA_LINHA = 3.0  # pontos: palavras com `top` até este valor de distância estão na mesma linha
VALOR = r'\d{1,3}(?:\.\d{3})*,\d{2}|\d+,\d{2}'
RX_DATA = re.compile(r'^\d{2}/\d{2}/\d{4}$')
RX_VALOR = re.compile(rf'^(?:{VALOR})$')
RX_INTEIRO = re.compile(r'^\d+$')
RX_CABECALHO_SECAO = re.compile(rf'^(\d+)\s+itens\s+\[PM\]\s+(.+?)\s+Apresentado:\s*({VALOR})\s+Liberado:\s*({VALOR})(?:\s+Glosa:\s*({VALOR}))?\s*$')
RX_TOTAL = re.compile(rf'^Total\((\d+)\)\s+(\d+)\s+({VALOR})\s+({VALOR})\s+({VALOR})\s+({VALOR})\s*$')
RX_RESUMO_SECAO = re.compile(rf'(\d+)\s+itens\s+({VALOR})\s+({VALOR})\s+({VALOR})\s+({VALOR})')
RX_RODAPE = re.compile(r'^(Desenvolvido por|Impresso em|OPS - |Unimed |Rua |Telefone)')

CABECALHO_CSV = ['Comp', 'Prestador', 'Secao', 'Dt item', 'Item', 'Conta', 'Guia', 'Qt item', 'Vl apresentado', 'Vl liberado', 'Vl glosa', 'Prorata', 'Nome']


class ErroExtracao(Exception):
    """O PDF não é o que se esperava, ou o que foi lido não bate com os totais do próprio PDF."""


@dataclass
class Linha:
    top: float
    palavras: list

    @property
    def texto(self) -> str:
        return ' '.join(w['text'] for w in self.palavras)


@dataclass
class Resultado:
    arquivo: str
    competencia: str  # AAAA-MM
    prestador_codigo: str
    prestador_nome: str
    secao: str | None = None  # nome da seção de recurso, ou None se o PDF não tem
    itens: list = field(default_factory=list)
    totais_pdf: dict = field(default_factory=dict)
    avisos: list = field(default_factory=list)
    conferencias: list = field(default_factory=list)


def centavos(texto: str) -> int:
    return int(texto.replace('.', '').replace(',', ''))


def reais(c: int) -> str:
    """Centavos -> '3.756,00' (para mensagens)."""
    return f'{c // 100:,}'.replace(',', '.') + f',{c % 100:02d}'


def linhas_da_pagina(pagina) -> list[Linha]:
    palavras = pagina.extract_words(x_tolerance=2, y_tolerance=2, keep_blank_chars=False)
    palavras.sort(key=lambda w: (w['top'], w['x0']))
    linhas: list[Linha] = []
    for w in palavras:
        if linhas and abs(w['top'] - linhas[-1].top) <= TOLERANCIA_LINHA:
            linhas[-1].palavras.append(w)
        else:
            linhas.append(Linha(w['top'], [w]))
    for linha in linhas:
        linha.palavras.sort(key=lambda w: w['x0'])

    return linhas


def centro(w: dict) -> float:
    return (w['x0'] + w['x1']) / 2


# ------------------------------------------------------------------ cabeçalho do relatório e RESUMO

def ler_identificacao(linhas: list[Linha], arquivo: str) -> tuple[str, str, str]:
    """Competência (AAAA-MM), código e nome do prestador, lidos na primeira página."""
    textos = [l.texto for l in linhas]
    if not any(re.search(r'Demonstrativo de Produ', t) for t in textos):
        raise ErroExtracao('não parece o «Demonstrativo de Produção Geral Glosas» da Unimed (título não encontrado na primeira página)')
    competencia = None
    for t in textos:
        m = re.search(r'Compet\S*\s+(\d{2})/(\d{4})', t)
        if m:
            competencia = f'{m.group(2)}-{m.group(1)}'
            break
    if competencia is None:
        raise ErroExtracao('competência não encontrada na primeira página')
    for t in textos:
        m = re.match(r'^(\d{6,10})\s+-\s+(.+)$', t)
        if m:
            return competencia, m.group(1), m.group(2).strip()
    raise ErroExtracao('código e nome do prestador não encontrados na primeira página (esperava «21000430 - NOME»)')


def ler_resumo(paginas) -> tuple[int, dict]:
    """Procura o RESUMO nas últimas páginas. Devolve (índice da página, {nome da seção: dados})."""
    total = len(paginas)
    for i in range(total - 1, max(total - 4, -1), -1):
        linhas = linhas_da_pagina(paginas[i])
        inicio = next((k for k, l in enumerate(linhas) if l.palavras and l.palavras[0]['text'] == 'RESUMO'), None)
        if inicio is None:
            continue
        secoes: dict[str, dict] = {}
        for l in linhas[inicio + 1:]:
            if not l.texto.startswith('[PM]'):
                continue
            resto = l.texto[4:].strip()
            nome = re.split(r'\s+(?=\d)', resto, maxsplit=1)[0].strip()
            m = RX_RESUMO_SECAO.search(resto)
            secoes[nome] = {
                'itens': int(m.group(1)), 'apr': centavos(m.group(2)), 'lib': centavos(m.group(3)),
                'glo': centavos(m.group(4)), 'pro': centavos(m.group(5)),
            } if m else {}
        return i, secoes
    raise ErroExtracao('RESUMO não encontrado nas últimas páginas do PDF')


# ------------------------------------------------------------------ linhas da seção

def colunas_do_cabecalho(linhas: list[Linha], a_partir_de: int) -> dict[str, float]:
    """Centro de cada coluna numérica, lido da linha de cabeçalho da tabela («Conta Guia Qtd. ... Vl Apresent ...»)."""
    for l in linhas[a_partir_de:a_partir_de + 6]:
        palavras = {w['text']: w for w in l.palavras}
        if 'Conta' not in palavras or 'Guia' not in palavras:
            continue
        ordem = l.palavras

        def par(indice: int) -> float:
            # Cabeçalho de duas palavras («Vl Apresent», «Vl Liberado», «Valor Glosa»): centro do par.
            return (ordem[indice - 1]['x0'] + ordem[indice]['x1']) / 2

        achado = {'conta': centro(palavras['Conta']), 'guia': centro(palavras['Guia'])}
        for i, w in enumerate(ordem):
            t = w['text']
            if t == 'Qtd.':
                achado['qtd'] = centro(w)
            elif t.startswith('Apresent') and i > 0:
                achado['apr'] = par(i)
            elif t.startswith('Liberado') and i > 0:
                achado['lib'] = par(i)
            elif t == 'Glosa' and i > 0:
                achado['glo'] = par(i)
            elif t.startswith('Desconto'):
                achado['pro'] = centro(w)
        if {'conta', 'guia', 'qtd', 'apr', 'lib', 'glo', 'pro'} <= achado.keys():
            return achado
    raise ErroExtracao('cabeçalho da tabela de recursos não reconhecido (esperava Conta, Guia, Qtd., Vl Apresent, Vl Liberado, Valor Glosa, Desconto/Prorata)')


def ler_linha_do_item(linha: Linha, cols: dict[str, float], rotulo: str) -> dict:
    limite_descricao = cols['conta'] - 20
    limite_nome = cols['pro'] + 15
    campos: dict[str, str] = {}
    descricao: list[str] = []
    nome: list[str] = []
    data = None
    for w in linha.palavras:
        t = w['text']
        if data is None:
            if not RX_DATA.match(t):
                raise ErroExtracao(f'{rotulo}: a linha não começa pela data do item')
            data = t
            continue
        if w['x1'] <= limite_descricao:
            descricao.append(t)
        elif w['x0'] >= limite_nome:
            nome.append(t)
        elif RX_VALOR.match(t) or RX_INTEIRO.match(t):
            coluna = min(cols, key=lambda c: abs(centro(w) - cols[c]))
            if abs(centro(w) - cols[coluna]) > 30:
                raise ErroExtracao(f'{rotulo}: número «{t}» fora de qualquer coluna')
            if coluna in campos:
                raise ErroExtracao(f'{rotulo}: duas células na coluna «{coluna}»')
            campos[coluna] = t
        else:
            raise ErroExtracao(f'{rotulo}: texto «{t}» fora do lugar esperado')
    if 'guia' not in campos or not RX_INTEIRO.match(campos['guia']):
        raise ErroExtracao(f'{rotulo}: linha com data e sem guia')
    for coluna in ('apr', 'lib', 'glo', 'pro'):
        if coluna in campos and not RX_VALOR.match(campos[coluna]):
            raise ErroExtracao(f'{rotulo}: valor inválido na coluna «{coluna}»')

    return {
        'data': data, 'item': ' '.join(descricao), 'conta': campos.get('conta', ''), 'guia': campos['guia'],
        'qtd': campos.get('qtd', ''), 'apr': campos.get('apr'), 'lib': campos.get('lib'), 'glo': campos.get('glo'), 'pro': campos.get('pro'),
        'nome': ' '.join(nome),
    }


def extrair(caminho: str | Path) -> Resultado:
    if pdfplumber is None:
        raise ErroExtracao('a biblioteca pdfplumber não está instalada (pip install pdfplumber)')
    caminho = Path(caminho)
    with pdfplumber.open(caminho) as pdf:
        paginas = pdf.pages
        if not paginas:
            raise ErroExtracao('PDF sem páginas')
        competencia, codigo, nome_prestador = ler_identificacao(linhas_da_pagina(paginas[0]), caminho.name)
        r = Resultado(caminho.name, competencia, codigo, nome_prestador)

        pagina_resumo, resumo = ler_resumo(paginas)
        recurso = {n: d for n, d in resumo.items() if 'RECURSO' in n.upper()}
        outras = [n for n in resumo if 'RECURSO' not in n.upper() and n.upper() != 'SP/SADT']
        for n in outras:
            r.avisos.append(f'O RESUMO traz a seção «{n}», que este script não lê. Se ela importa, avise quem mantém o sistema.')
        if len(recurso) > 1:
            raise ErroExtracao('o RESUMO traz mais de uma seção de recurso: ' + ', '.join(recurso))
        if not recurso:
            return r  # PDF sem recursos neste ciclo: nada a extrair
        r.secao, esperado = next(iter(recurso.items()))
        if not esperado:
            raise ErroExtracao(f'o RESUMO cita a seção «{r.secao}», mas não consegui ler a linha de totais dela')

        # Anda para trás, da página do RESUMO até a do cabeçalho da seção («N itens [PM] PG RECURSO ...»).
        limite_paginas = esperado['itens'] // 10 + 3
        regioes: list[tuple[int, list[Linha]]] = []
        cabecalho_secao = None
        cols = None
        for i in range(pagina_resumo, max(pagina_resumo - limite_paginas, -1), -1):
            linhas = linhas_da_pagina(paginas[i])
            achou = next((k for k, l in enumerate(linhas) if (m := RX_CABECALHO_SECAO.match(l.texto)) and 'RECURSO' in m.group(2).upper()), None)
            if achou is not None:
                cabecalho_secao = RX_CABECALHO_SECAO.match(linhas[achou].texto)
                cols = colunas_do_cabecalho(linhas, achou + 1)
                regioes.append((i, linhas[achou + 1:]))
                break
            regioes.append((i, linhas))
        if cabecalho_secao is None or cols is None:
            raise ErroExtracao(f'o cabeçalho da seção «{r.secao}» não foi encontrado perto do RESUMO')
        regioes.reverse()

        linha_total = None
        itens = []
        for i, linhas in regioes:
            for l in linhas:
                texto = l.texto
                m_total = RX_TOTAL.match(texto)
                if m_total:
                    linha_total = m_total
                    break
                if texto.startswith('RESUMO') or texto.startswith('[PM]'):
                    break
                if RX_RODAPE.match(texto) or 'Página:' in texto or 'Pagina:' in texto:
                    continue
                if not l.palavras or not RX_DATA.match(l.palavras[0]['text']):
                    # Linha de cabeçalho repetido ou de rodapé que não reconheci: só aceito se não tiver número de tabela.
                    if any(RX_VALOR.match(w['text']) for w in l.palavras):
                        raise ErroExtracao(f'página {i + 1}: linha com valores e sem data do item (linha quebrada em duas?)')
                    continue
                itens.append(ler_linha_do_item(l, cols, f'página {i + 1}, linha {len(itens) + 1} da seção'))
            if linha_total is not None:
                break
        if linha_total is None:
            raise ErroExtracao('a linha «Total(N)» da seção não foi encontrada')

    # Linha sem valor numa coluna: a Unimed deixa em branco o que é zero. Vale 0,00, e o total do PDF confirma.
    for it in itens:
        for coluna in ('apr', 'lib', 'glo', 'pro'):
            if it[coluna] is None:
                it[coluna] = '0,00'
                r.avisos.append(f'A guia {it["guia"]} veio sem valor na coluna «{ {"apr": "Vl Apresent", "lib": "Vl Liberado", "glo": "Valor Glosa", "pro": "Desconto/Prorata"}[coluna] }» (célula em branco no PDF); assumi 0,00.')
    r.itens = itens

    soma = {c: sum(centavos(it[c]) for it in itens) for c in ('apr', 'lib', 'glo', 'pro')}
    n = len(itens)
    c_cab = {'itens': int(cabecalho_secao.group(1)), 'apr': centavos(cabecalho_secao.group(3)), 'lib': centavos(cabecalho_secao.group(4))}
    c_tot = {'itens': int(linha_total.group(1)), 'apr': centavos(linha_total.group(3)), 'lib': centavos(linha_total.group(4)),
             'glo': centavos(linha_total.group(5)), 'pro': centavos(linha_total.group(6))}
    r.totais_pdf = {'itens': n, **{c: soma[c] for c in soma}}
    problemas = []
    for rotulo, fonte in (('cabeçalho da seção', c_cab), ('linha Total(N)', c_tot), ('RESUMO', esperado)):
        for chave, lido in (('itens', n), ('apr', soma['apr']), ('lib', soma['lib']), ('glo', soma['glo']), ('pro', soma['pro'])):
            if chave in fonte and fonte[chave] != lido:
                legenda = {'itens': 'itens', 'apr': 'apresentado', 'lib': 'liberado', 'glo': 'glosa', 'pro': 'desconto/prorata'}[chave]
                esperado_txt = str(fonte[chave]) if chave == 'itens' else 'R$ ' + reais(fonte[chave])
                lido_txt = str(lido) if chave == 'itens' else 'R$ ' + reais(lido)
                problemas.append(f'{legenda}: li {lido_txt}, o {rotulo} diz {esperado_txt}')
    if problemas:
        raise ErroExtracao('o que li não bate com os totais do próprio PDF (nada foi gravado): ' + '; '.join(problemas))
    r.conferencias = [
        f'{n} itens, apresentado R$ {reais(soma["apr"])}, liberado R$ {reais(soma["lib"])}: bate com o cabeçalho da seção, a linha Total({c_tot["itens"]}) e o RESUMO do PDF',
    ]
    guias = [it['guia'] for it in itens]
    repetidas = sorted({g for g in guias if guias.count(g) > 1})
    if repetidas:
        r.avisos.append(f'{len(repetidas)} guia(s) aparecem mais de uma vez na seção de recurso: {", ".join(repetidas[:8])}.')

    return r


# ------------------------------------------------------------------ CSV

def para_iso(data_br: str) -> str:
    d, m, a = data_br.split('/')
    return f'{a}-{m}-{d}'


def nome_do_csv(r: Resultado, pdf: Path) -> str:
    m = re.match(r'^([A-Za-z]{2,5})_', pdf.stem)
    prefixo = m.group(1).upper() if m else r.prestador_codigo
    return f'{prefixo}_RECURSOS_{r.competencia.replace("-", "")}.csv'


def gravar_csv(r: Resultado, destino: Path) -> None:
    destino.parent.mkdir(parents=True, exist_ok=True)
    with open(destino, 'w', encoding='utf-8-sig', newline='') as f:
        w = csv.writer(f, delimiter=';', quoting=csv.QUOTE_MINIMAL, lineterminator='\r\n')
        w.writerow(CABECALHO_CSV)
        for it in r.itens:
            w.writerow([
                f'{r.competencia}-01', f'{r.prestador_codigo} - {r.prestador_nome}', r.secao, para_iso(it['data']), it['item'], it['conta'], it['guia'],
                it['qtd'] or '0', it['apr'], it['lib'], it['glo'], it['pro'], it['nome'],
            ])


# ------------------------------------------------------------------ linha de comando

def pdfs_de(argumentos: list[str]) -> list[Path]:
    achados: list[Path] = []
    for a in argumentos:
        p = Path(a)
        if p.is_dir():
            achados += sorted(x for x in p.iterdir() if x.is_file() and x.suffix.lower() == '.pdf')
        else:
            achados.append(p)

    return achados


def main(argv: list[str] | None = None) -> int:
    if hasattr(sys.stdout, 'reconfigure'):
        sys.stdout.reconfigure(encoding='utf-8', errors='replace')
        sys.stderr.reconfigure(encoding='utf-8', errors='replace')
    ap = argparse.ArgumentParser(description='Extrai a seção PG RECURSO DE GLOSAS do PDF do demonstrativo da Unimed e grava um CSV.')
    ap.add_argument('pdf', nargs='+', help='PDF(s) do demonstrativo ou pasta com PDFs')
    ap.add_argument('--saida', help='pasta dos CSV (padrão: a pasta de cada PDF)')
    args = ap.parse_args(argv)

    arquivos = pdfs_de(args.pdf)
    if not arquivos:
        print('Nenhum PDF encontrado.', file=sys.stderr)
        return 1
    codigo = 0
    for pdf in arquivos:
        print(pdf.name)
        if not pdf.is_file():
            print('  ERRO: arquivo não encontrado.')
            codigo = max(codigo, 1)
            continue
        try:
            r = extrair(pdf)
        except ErroExtracao as e:
            print(f'  ERRO: {e}')
            codigo = max(codigo, 2)
            continue
        except Exception as e:  # PDF corrompido, protegido etc.
            print(f'  ERRO ao abrir o PDF: {type(e).__name__}: {e}')
            codigo = max(codigo, 1)
            continue
        print(f'  competência {r.competencia[5:]}/{r.competencia[:4]} · prestador {r.prestador_codigo} - {r.prestador_nome}')
        for aviso in r.avisos:
            print(f'  AVISO: {aviso}')
        if r.secao is None:
            print('  Este PDF não tem seção de recurso de glosas neste ciclo: nada a gravar.')
            continue
        for c in r.conferencias:
            print(f'  {r.secao}: {c}')
        destino = Path(args.saida) / nome_do_csv(r, pdf) if args.saida else pdf.with_name(nome_do_csv(r, pdf))
        gravar_csv(r, destino)
        print(f'  gravado: {destino}')

    return codigo


if __name__ == '__main__':
    sys.exit(main())
