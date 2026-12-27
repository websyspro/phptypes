'use strict';

const { spawn } = require('child_process');

/** Conversa com o php-type-server por stdin/stdout, no formato do Language Server Protocol. */
class Cliente {
    /**
     * @param {string} php executável do PHP
     * @param {string} servidor caminho do php-type-server
     * @param {{ cwd: string, aoNotificar: Function, aoRegistrar: Function, aoCair: Function }} opcoes
     */
    constructor(php, servidor, opcoes) {
        this.opcoes = opcoes;
        this.pendentes = new Map();
        this.proximoId = 1;
        this.buffer = Buffer.alloc(0);
        this.encerrado = false;

        // cwd fixo: no Windows, um "php.exe" na pasta atual teria prioridade sobre o PATH.
        this.processo = spawn(php, [servidor], { cwd: opcoes.cwd, windowsHide: true });
        this.processo.on('error', (e) => this.cair(e));
        this.processo.on('exit', (codigo) => this.cair(new Error(`o servidor saiu com código ${codigo}`)));
        this.processo.stdin.on('error', () => {}); // a queda já chega por 'exit'
        this.processo.stderr.on('data', (d) => opcoes.aoRegistrar(d.toString()));
        this.processo.stdout.on('data', (d) => this.receber(d));
    }

    pedir(method, params) {
        if (this.encerrado) {
            return Promise.reject(new Error('servidor parado'));
        }
        const id = this.proximoId++;
        return new Promise((resolve, reject) => {
            this.pendentes.set(id, { resolve, reject });
            this.enviar({ id, method, params });
        });
    }

    notificar(method, params) {
        if (!this.encerrado) {
            this.enviar({ method, params });
        }
    }

    async parar() {
        if (this.encerrado) {
            return;
        }
        this.parando = true;
        const limite = setTimeout(() => this.processo.kill(), 1000);
        try {
            await this.pedir('shutdown');
            this.notificar('exit');
        } catch {
            // já tinha caído
        }
        this.processo.once('exit', () => clearTimeout(limite));
    }

    enviar(mensagem) {
        const corpo = Buffer.from(JSON.stringify({ jsonrpc: '2.0', ...mensagem }));
        this.processo.stdin.write(`Content-Length: ${corpo.length}\r\n\r\n`);
        this.processo.stdin.write(corpo);
    }

    receber(dados) {
        this.buffer = Buffer.concat([this.buffer, dados]);
        for (;;) {
            const fimCabecalho = this.buffer.indexOf('\r\n\r\n');
            if (fimCabecalho < 0) {
                return;
            }
            const tamanho = Number(/Content-Length: (\d+)/i.exec(this.buffer.toString('ascii', 0, fimCabecalho))?.[1]);
            const inicio = fimCabecalho + 4;
            if (!(this.buffer.length >= inicio + tamanho)) {
                return;
            }
            const mensagem = JSON.parse(this.buffer.toString('utf8', inicio, inicio + tamanho));
            this.buffer = this.buffer.subarray(inicio + tamanho);
            this.tratar(mensagem);
        }
    }

    tratar(mensagem) {
        if (mensagem.method) {
            this.opcoes.aoNotificar(mensagem.method, mensagem.params);
            return;
        }
        const pendente = this.pendentes.get(mensagem.id);
        this.pendentes.delete(mensagem.id);
        if (mensagem.error) {
            pendente?.reject(new Error(mensagem.error.message));
        } else {
            pendente?.resolve(mensagem.result);
        }
    }

    cair(erro) {
        if (this.encerrado) {
            return;
        }
        this.encerrado = true;
        for (const { reject } of this.pendentes.values()) {
            reject(erro);
        }
        this.pendentes.clear();
        if (!this.parando) {
            this.opcoes.aoCair(erro);
        }
    }
}

module.exports = { Cliente };
