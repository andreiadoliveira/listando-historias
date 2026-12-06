# 📚🎬 Listando Histórias — BiblioDeka & FilmoDeka

Caderno digital de curadoria literária, audiovisual e acompanhamento de consumo cultural desenvolvido em **PHP 8+**, **MySQL** e **Tailwind CSS**, com arquitetura enxuta em arquivo único (`index.php`), área pública de visualização e painel administrativo protegido por senha.

🌐 **Aplicação em produção:** [andreiadoliveira.com.br/listando-historias](https://andreiadoliveira.com.br/listando-historias/)

---

## ✨ Funcionalidades

### 📖 BiblioDeka (Livros & Publicações)
* Cadastro completo com **Título**, **Status** (*Quero Ler*, *Na Estante*, *Lendo*, *Finalizado*, *Relendo*), **Autor(a)**, **Nacionalidade / Literatura**, **Gênero Textual**, **Gênero Temático**, **Formato** (*paperback*, *hardcover*, *e-book*, *audiobook*), **Datas de Início e Término**, **Nota (1 a 5 com meias estrelas)**, **Desafio**, **Link de resenha** e marcador de **Acervo Pessoal**.
* **Bookmark automático:** Cálculo em tempo real de páginas lidas pelo total de páginas (`X/Y páginas`) com barra de progresso e atalhos rápidos (`+10 pág` e conclusão com 1 clique).

### 🎬 FilmoDeka (Filmes, Séries, Minisséries & Novelas)
* Cadastro detalhado com **Título**, **Tipo** (*Longa Metragem*, *Longa Metragem de Animação*, *Série*, *Minissérie*, *Novela*, *Documentário*, *Curta-Metragem*, *Especial*), **Ano de Estreia**, **Status** (*Quero Ver*, *Na Estante*, *Visto*, *Revisto*), **Data em que foi assistido**, **Gênero Principal**, **Nota (1 a 5)**, **Direção**, **Roteiro**, **Formato** (*Streaming*, *Cinema*, *TV Aberta*, *TV à Cabo*, *Cabine de Imprensa*, *DVD*, *Blu-ray*, *VHS*, *File*), **Canal / Plataforma**, **Temporada**, **Desafio**, **Link** e **Acervo Pessoal**.
* **Total Assistido inteligente:** Acompanhamento de episódios vistos pelo total (`X/Y ep.`) com botão rápido `+1 ep`, ocultando automaticamente a barra de progresso quando o total de episódios for `0` (como em longas-metragens).

### 📊 Dashboard & Estatísticas
* Indicadores dinâmicos de livros concluídos, páginas lidas, obras audiovisuais assistidas, média geral de notas e itens do acervo pessoal.
* **Filtros temporais e por desafio:** Atalhos rápidos (*Todo o período*, *Este mês*, *Últimos 30 dias*, *Últimos 3 meses*, *Este ano*), intervalo personalizado (*Data Inicial* e *Data Final*) e filtro por desafio específico.
* **Gráfico de evolução mensal**, ranking de gêneros mais consumidos e barra de progresso nos desafios do período selecionado.

### 🔐 Segurança & Portabilidade de Dados
* **Área Pública vs. Área Administrativa:** Visitantes podem navegar pelo acervo, filtrar, alternar entre cards e tabela, consultar estatísticas e exportar dados. Cadastros, edições, exclusões e importações são bloqueados por autenticação de administrador (`password_verify` com bcrypt), proteção CSRF e bloqueio contra força bruta.
* **Auto-instalação MySQL:** As tabelas relacionais `bibliodeka` e `filmodeka` são criadas automaticamente na primeira execução.
* **Importação & Exportação:** Suporte completo para planilhas **CSV** (com download de modelos padrão UTF-8 com BOM) e backups **JSON**.

---

## 🚀 Como Instalar na sua Hospedagem

### 1. Pré-requisitos
* Servidor web com **PHP 8.0+** (com extensão `pdo_mysql` ativa)
* Banco de dados **MySQL 5.7+** ou **MariaDB 10.3+**

### 2. Configuração Segura (Fora da Pasta Pública)
Para manter suas credenciais inacessíveis pela internet, crie um arquivo chamado `deka_config.php` **um ou dois níveis acima da pasta pública (`public_html`)** com o conteúdo abaixo:

```php
<?php
define('DB_HOST', 'localhost');
define('DB_NAME', 'nome_do_seu_banco');
define('DB_USER', 'usuario_do_seu_banco');
define('DB_PASS', 'senha_do_seu_banco');

// Gere o hash da sua senha pelo terminal com:
// php -r 'echo password_hash("SuaSenhaForte", PASSWORD_DEFAULT) . PHP_EOL;'
define('ADMIN_PASSWORD_HASH', '$2y$10$cole_aqui_o_hash_gerado');
```

> **Nota:** O `index.php` busca automaticamente o `deka_config.php` na raiz da conta (`../../deka_config.php`), um nível acima (`../deka_config.php`) ou no próprio diretório (`./deka_config.php`).

### 3. Upload da Aplicação
1. Crie uma pasta no diretório público do seu domínio (por exemplo, `public_html/bibliodeka/`).
2. Envie o arquivo `index.php` para dentro dessa pasta.
3. Acesse a URL pelo navegador — as tabelas `bibliodeka` e `filmodeka` serão criadas automaticamente no banco configurado.

---

## 📂 Estrutura Recomendada do Repositório

```text
deka-cultural/
├── index.php                  # Aplicação completa (Backend PHP/PDO + Frontend)
├── deka_config.example.php    # Modelo de configuração sem dados sensíveis
├── .gitignore                 # Impede o envio de senhas e backups locais
└── README.md                  # Documentação do projeto
```

### Exemplo de `.gitignore`
```gitignore
deka_config.php
*.json
*.csv
```

---

## 🛠️ Tecnologias Utilizadas
* **Backend:** PHP 8+, PDO (MySQL)
* **Frontend:** HTML5, Tailwind CSS (CDN), JavaScript (Vanilla ES6+)
* **Tipografia & Ícones:** Google Fonts (*Playfair Display* & *Plus Jakarta Sans*) e Font Awesome 6

---

## 📄 Licença
Projeto pessoal desenvolvido para curadoria e organização de consumo cultural. Sinta-se à vontade para usar como referência ou adaptar para o seu próprio acervo.
