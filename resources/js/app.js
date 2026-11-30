import './bootstrap';

import Alpine from 'alpinejs';

/**
 * Parser kalkulator terpusat DRC Stock Control (shunting-yard murni tanpa eval/Function).
 * Mendukung +, -, *, /, kurung (), koma desimal, x/X, :, dan tanda unary +/- di awal atau setelah '('.
 * Bebas bug bilangan oktal pada awalan nol (mis. "010" tetap dibaca 10, sama persis dengan backend PHP).
 */
window.DRCCalc = {
    eval(raw, decimals = 2) {
        if (raw === null || raw === undefined) return null;

        const expr = String(raw)
            .replace(/,/g, '.')
            .replace(/[xX]/g, '*')
            .replace(/:/g, '/')
            .replace(/\s+/g, '');

        if (!expr || !/^[0-9.+\-*\/()]+$/.test(expr)) return null;

        const tokens = expr.match(/\d+(?:\.\d+)?|[+\-*\/()]/g);
        if (!tokens || tokens.join('') !== expr) return null;

        const prec = { '+': 1, '-': 1, '*': 2, '/': 2 };
        const isNumToken = (t) => /^\d+(?:\.\d+)?$/.test(t);
        const output = [];
        const ops = [];

        for (let idx = 0; idx < tokens.length; idx++) {
            const t = tokens[idx];
            const prev = idx > 0 ? tokens[idx - 1] : null;

            if (isNumToken(t)) {
                if (prev === ')') return null;
                output.push(Number(t));
            } else if (t === '(') {
                if (prev !== null && (isNumToken(prev) || prev === ')')) return null;
                ops.push(t);
            } else if (t === ')') {
                if (prev === null || prev === '(' || Object.prototype.hasOwnProperty.call(prec, prev)) {
                    return null;
                }
                while (ops.length > 0 && ops[ops.length - 1] !== '(') {
                    output.push(ops.pop());
                }
                if (ops.length === 0) return null;
                ops.pop();
            } else if (Object.prototype.hasOwnProperty.call(prec, t)) {
                if (prev !== null && Object.prototype.hasOwnProperty.call(prec, prev)) {
                    return null;
                }

                const isStartOrAfterOpen = (idx === 0 || prev === '(');
                if (isStartOrAfterOpen) {
                    if (t === '+' || t === '-') {
                        output.push(0);
                    } else {
                        return null;
                    }
                }

                while (
                    ops.length > 0
                    && ops[ops.length - 1] !== '('
                    && prec[ops[ops.length - 1]] >= prec[t]
                ) {
                    output.push(ops.pop());
                }
                ops.push(t);
            } else {
                return null;
            }
        }

        while (ops.length > 0) {
            const op = ops.pop();
            if (op === '(' || op === ')') return null;
            output.push(op);
        }

        const stack = [];
        for (const token of output) {
            if (typeof token === 'number') {
                stack.push(token);
            } else {
                if (stack.length < 2) return null;
                const b = stack.pop();
                const a = stack.pop();
                if (token === '+') stack.push(a + b);
                else if (token === '-') stack.push(a - b);
                else if (token === '*') stack.push(a * b);
                else if (token === '/') {
                    if (Math.abs(b) < 1e-12) return null;
                    stack.push(a / b);
                }
            }
        }

        if (stack.length !== 1 || !Number.isFinite(stack[0])) return null;

        const factor = Math.pow(10, decimals);
        const rounded = Math.round(stack[0] * factor) / factor;
        return Object.is(rounded, -0) ? 0 : rounded;
    },

    evalNonNegative(raw, decimals = 8) {
        const val = this.eval(raw, decimals);
        return (val !== null && val >= 0) ? val : null;
    }
};

window.Alpine = Alpine;

Alpine.start();