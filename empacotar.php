<?php

/** Gera o instalador da extensão do VS Code (.vsix). Uso: php empacotar.php */

declare(strict_types=1);

const CONTEUDO = ['package.json', 'README.md', 'php-type', 'php-type-server', 'src/*.php', 'vscode/*'];

chdir(__DIR__);
$pacote = json_decode(file_get_contents('package.json'), true, 512, JSON_THROW_ON_ERROR);
$x = fn (string $texto): string => htmlspecialchars($texto, ENT_XML1 | ENT_QUOTES);
$destino = "$pacote[name]-$pacote[version].vsix";

$manifesto = <<<XML
    <?xml version="1.0" encoding="utf-8"?>
    <PackageManifest Version="2.0.0" xmlns="http://schemas.microsoft.com/developer/vsx-schema/2011">
      <Metadata>
        <Identity Language="en-US" Id="{$x($pacote['name'])}" Version="{$x($pacote['version'])}" Publisher="{$x($pacote['publisher'])}"/>
        <DisplayName>{$x($pacote['displayName'])}</DisplayName>
        <Description xml:space="preserve">{$x($pacote['description'])}</Description>
        <Categories>{$x(implode(',', $pacote['categories']))}</Categories>
        <Properties>
          <Property Id="Microsoft.VisualStudio.Code.Engine" Value="{$x($pacote['engines']['vscode'])}"/>
        </Properties>
      </Metadata>
      <Installation><InstallationTarget Id="Microsoft.VisualStudio.Code"/></Installation>
      <Dependencies/>
      <Assets>
        <Asset Type="Microsoft.VisualStudio.Code.Manifest" Path="extension/package.json" Addressable="true"/>
        <Asset Type="Microsoft.VisualStudio.Services.Content.Details" Path="extension/README.md" Addressable="true"/>
      </Assets>
    </PackageManifest>
    XML;

$tipos = <<<XML
    <?xml version="1.0" encoding="utf-8"?>
    <Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
      <Default Extension="json" ContentType="application/json"/>
      <Default Extension="js" ContentType="application/javascript"/>
      <Default Extension="php" ContentType="text/plain"/>
      <Default Extension="md" ContentType="text/markdown"/>
      <Default Extension="vsixmanifest" ContentType="text/xml"/>
      <Override PartName="/extension/php-type" ContentType="text/plain"/>
      <Override PartName="/extension/php-type-server" ContentType="text/plain"/>
    </Types>
    XML;

$zip = new ZipArchive();
if ($zip->open($destino, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Não foi possível criar $destino\n");
    exit(1);
}
$zip->addFromString('extension.vsixmanifest', $manifesto);
$zip->addFromString('[Content_Types].xml', $tipos);
foreach (CONTEUDO as $padrao) {
    $arquivos = glob($padrao);
    if ($arquivos === []) {
        fwrite(STDERR, "Nada encontrado em $padrao\n");
        exit(1);
    }
    foreach ($arquivos as $arquivo) {
        $zip->addFile($arquivo, "extension/$arquivo");
    }
}
$total = $zip->numFiles;
if (!$zip->close()) {
    fwrite(STDERR, "Não foi possível gravar $destino\n");
    exit(1);
}

printf("%s: %d arquivos, %.0f KB\n", $destino, $total, filesize($destino) / 1024);
