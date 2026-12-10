<?php

namespace R2soft\NfseNacional\Tests;

use PHPUnit\Framework\TestCase;
use R2soft\NfseNacional\NfseNacionalService;
use R2soft\NfseNacional\SefinClient;
use R2soft\NfseNacional\SefinSemResposta;

/** Sefin simulada para a consulta de eventos (mesma ideia do SefinFalsa, com outro nome para o arquivo rodar sozinho). */
class SefinFalsaEventos extends SefinClient
{
    public $respostas;
    public $chamadas = [];

    public function __construct(array $respostas)
    {
        parent::__construct('hom', '', '');
        $this->respostas = $respostas;
    }

    protected function requisitar(string $metodo, string $caminho, ?string $corpo = null): array
    {
        $this->chamadas[] = [$metodo, $caminho];
        $r = array_shift($this->respostas);
        if ($r instanceof \Throwable) {
            throw $r;
        }
        return $r;
    }
}

class SituacaoCancelamentoTest extends TestCase
{
    private const CHAVE = '52118002211222333000181000000000064526110000000001';

    /** @var SefinFalsaEventos */
    private $sefin;

    private function servico(array $respostas): NfseNacionalService
    {
        $this->sefin = new SefinFalsaEventos($respostas);
        return new NfseNacionalService(function (): SefinClient {
            return $this->sefin;
        });
    }

    private static function config(): array
    {
        return ['ambiente' => 'prod', 'certificado_conteudo' => CertificadoDeTeste::pfx('s'), 'certificado_senha' => 's'];
    }

    /** Pedido de evento como o da Sefin: o grupo e{codigo} identifica o tipo do evento. */
    private static function eventoGzip(string $codigo, string $chave = self::CHAVE): string
    {
        return base64_encode(gzencode(
            '<pedRegEvento xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01"><infPedReg Id="PRE'
            . $chave . $codigo . '"><chNFSe>' . $chave . '</chNFSe><e' . $codigo . '><xDesc>Evento</xDesc></e'
            . $codigo . '></infPedReg></pedRegEvento>'
        ));
    }

    public function testCodigoDoCancelamentoDentroDaChaveNaoContaComoCancelamento(): void
    {
        $chave = substr('101101' . self::CHAVE, 0, strlen(self::CHAVE));
        $r = $this->servico([[200, ['eventos' => [['eventoXmlGZipB64' => self::eventoGzip('105102', $chave)]]]], [404, ['erro' => ['codigo' => 'E2404']]], [404, ['erro' => ['codigo' => 'E2404']]]])
            ->situacaoCancelamento(self::config(), $chave);

        $this->assertNull($r['cancelada']);
    }

    public function testEventoDeCancelamentoDevolveTrue(): void
    {
        $r = $this->servico([[200, ['eventos' => [['eventoXmlGZipB64' => self::eventoGzip('101101')]]]]])
            ->situacaoCancelamento(self::config(), self::CHAVE);

        $this->assertSame(['cancelada' => true, 'mensagem' => 'NFS-e cancelada na Sefin.'], $r);
        $this->assertSame(['GET', '/nfse/' . self::CHAVE . '/eventos/101101'], $this->sefin->chamadas[0]);
    }

    public function testSemEventosNaSefinDevolveFalse(): void
    {
        $r = $this->servico([[404, ['erro' => ['codigo' => 'E2404', 'descricao' => 'Não há eventos para esta NFS-e.']]], [404, ['erro' => ['codigo' => 'E2404']]], [404, ['erro' => ['codigo' => 'E2404']]]])
            ->situacaoCancelamento(self::config(), self::CHAVE);

        $this->assertSame(['cancelada' => false, 'mensagem' => 'Nenhum evento de cancelamento na Sefin.'], $r);
        $this->assertSame([
            ['GET', '/nfse/' . self::CHAVE . '/eventos/101101'],
            ['GET', '/nfse/' . self::CHAVE . '/eventos/105102'],
            ['GET', '/nfse/' . self::CHAVE . '/eventos/105104'],
        ], $this->sefin->chamadas);
    }

    public function testErroDeServidorEhInconclusivo(): void
    {
        $r = $this->servico([[500, null], [404, ['erro' => ['codigo' => 'E2404']]], [404, ['erro' => ['codigo' => 'E2404']]]])->situacaoCancelamento(self::config(), self::CHAVE);

        $this->assertSame(['cancelada' => null, 'mensagem' => 'Consulta de eventos da NFS-e: HTTP 500'], $r);
    }

    public function testSemRespostaEhInconclusivo(): void
    {
        $r = $this->servico([new SefinSemResposta('timeout'), [404, ['erro' => ['codigo' => 'E2404']]], [404, ['erro' => ['codigo' => 'E2404']]]])->situacaoCancelamento(self::config(), self::CHAVE);

        $this->assertSame(['cancelada' => null, 'mensagem' => 'Sem resposta da Sefin: timeout'], $r);
    }

    public function testRespostaSemEventoReconhecivelEhInconclusivo(): void
    {
        $r = $this->servico([[200, ['chaveAcesso' => self::CHAVE]], [404, ['erro' => ['codigo' => 'E2404']]], [404, ['erro' => ['codigo' => 'E2404']]]])->situacaoCancelamento(self::config(), self::CHAVE);

        $this->assertSame(['cancelada' => null, 'mensagem' => 'Consulta de eventos da NFS-e: HTTP 200'], $r);
    }

    public function testEventoDeOutroCodigoNaoViraCancelada(): void
    {
        $r = $this->servico([[200, ['eventoXmlGZipB64' => self::eventoGzip('999999')]], [404, ['erro' => ['codigo' => 'E2404']]], [404, ['erro' => ['codigo' => 'E2404']]]])
            ->situacaoCancelamento(self::config(), self::CHAVE);

        $this->assertSame(['cancelada' => null, 'mensagem' => 'Consulta de eventos da NFS-e: HTTP 200'], $r);
    }

    public function testCancelamentoPorSubstituicaoDevolveTrue(): void
    {
        $r = $this->servico([[404, ['erro' => ['codigo' => 'E2404']]], [200, ['eventos' => [['eventoXmlGZipB64' => self::eventoGzip('105102')]]]]])
            ->situacaoCancelamento(self::config(), self::CHAVE);

        $this->assertSame(['cancelada' => true, 'mensagem' => 'NFS-e cancelada por substituição na Sefin.'], $r);
    }

    public function testCancelamentoDeferidoPorAnaliseFiscalDevolveTrue(): void
    {
        $r = $this->servico([[404, ['erro' => ['codigo' => 'E2404']]], [404, ['erro' => ['codigo' => 'E2404']]], [200, ['eventos' => [['eventoXmlGZipB64' => self::eventoGzip('105104')]]]]])
            ->situacaoCancelamento(self::config(), self::CHAVE);

        $this->assertSame(['cancelada' => true, 'mensagem' => 'NFS-e cancelada por análise fiscal na Sefin.'], $r);
    }

    public function testUm404EOutroErroNaoViraFalse(): void
    {
        $r = $this->servico([[404, ['erro' => ['codigo' => 'E2404']]], [500, null], [404, ['erro' => ['codigo' => 'E2404']]]])->situacaoCancelamento(self::config(), self::CHAVE);

        $this->assertSame(['cancelada' => null, 'mensagem' => 'Consulta de eventos da NFS-e: HTTP 500'], $r);
    }
}
