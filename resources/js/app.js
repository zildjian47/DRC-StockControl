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

/**
 * Helper filter tanggal, periode riwayat server, dan jam harian/shift (Opsi A) terpusat.
 * Menjamin perilaku 100% konsisten di seluruh tabel transaksi, Delay Delivery, Lot Tracer, & Modal Informasi Item.
 */
window.DRCFilter = {
    /**
     * Filter jam harian per shift (Opsi A).
     * - Normal (start <= end, mis. 07:00 - 16:00): hm >= start && hm <= end
     * - Shift malam / lintas tengah malam (start > end, mis. 22:00 - 06:00): hm >= start || hm <= end
     * - Salah satu kosong: batas satu sisi (>= start atau <= end)
     */
    matchTimeRange(hm, startTime, endTime) {
        const s = String(startTime || '').trim();
        const e = String(endTime || '').trim();
        if (!s && !e) return true;

        const t = String(hm || '').trim();
        if (!t) return false;

        if (s && e) {
            if (s <= e) {
                return t >= s && t <= e;
            }
            return t >= s || t <= e;
        }

        if (s && t < s) return false;
        if (e && t > e) return false;
        return true;
    },

    /**
     * Tentukan apakah perubahan input tanggal memerlukan muat ulang dari server
     * karena rentang yang diminta berada di luar data yang sudah dimuat saat ini.
     */
    shouldReloadPeriod({ loadedPeriod, loadedFrom, loadedTo, startDate, endDate }) {
        const lp = String(loadedPeriod || '30d');
        const lf = String(loadedFrom || '');
        const lt = String(loadedTo || '');
        const sd = String(startDate || '');
        const ed = String(endDate || '');

        if (lp === 'all') {
            return false;
        }

        if (lp === 'custom') {
            if (!sd && !ed) return true;
            if (lf && (!sd || sd < lf)) return true;
            if (lt && (!ed || ed > lt)) return true;
            return false;
        }

        // Mode 30d / 90d: muat ulang bila Tgl Mulai ATAU Tgl Akhir menyentuh tanggal lebih lama dari loadedFrom
        if (lf) {
            if (sd && sd < lf) return true;
            if (ed && ed < lf) return true;
        }

        return false;
    },

    /**
     * Bangun URL muat ulang ke server untuk perubahan input tanggal.
     */
    buildDateReloadUrl(indexBase, startDate, endDate) {
        const params = new URLSearchParams();
        if (startDate) params.set('start_date', startDate);
        if (endDate) params.set('end_date', endDate);
        const qs = params.toString();
        return qs ? `${indexBase}?${qs}` : indexBase;
    },

    /**
     * Tentukan label dropdown periode tampilan agar selalu sinkron dengan input tanggal.
     */
    resolveDisplayPeriod(loadedPeriod, startDate, endDate) {
        return (startDate || endDate) ? 'custom' : String(loadedPeriod || '30d');
    },

    /**
     * Tangani perubahan dropdown periode (30d / 90d / all).
     * Jika periode yang dipilih sama dengan data yang sudah dimuat di memori, cukup kosongkan tanggal tanpa reload.
     */
    handlePeriodChange(ctx) {
        if (ctx.period === 'custom') return;

        if (ctx.period === ctx.loadedPeriod) {
            ctx.startDate = '';
            ctx.endDate = '';
            if (typeof ctx.recalc === 'function') {
                ctx.recalc();
            }
            return;
        }

        if (ctx.period === '30d') {
            window.location.href = ctx.indexBase;
            return;
        }

        window.location.href = `${ctx.indexBase}?period=${encodeURIComponent(ctx.period)}`;
    },

    /**
     * Tangani perubahan input Tgl Mulai / Tgl Akhir secara seragam:
     * menjaga urutan tanggal, mengubah dropdown ke "Rentang Tanggal", dan reload ke server hanya jika perlu.
     */
    handleDateChange(ctx, changedField = 'start') {
        if (ctx.startDate && ctx.endDate && ctx.endDate < ctx.startDate) {
            if (changedField === 'end') {
                ctx.startDate = ctx.endDate;
            } else {
                ctx.endDate = ctx.startDate;
            }
        }

        const needReload = this.shouldReloadPeriod({
            loadedPeriod: ctx.loadedPeriod,
            loadedFrom: ctx.loadedFrom,
            loadedTo: ctx.loadedTo,
            startDate: ctx.startDate,
            endDate: ctx.endDate
        });

        if (needReload) {
            window.location.href = this.buildDateReloadUrl(ctx.indexBase, ctx.startDate, ctx.endDate);
            return;
        }

        ctx.period = this.resolveDisplayPeriod(ctx.loadedPeriod, ctx.startDate, ctx.endDate);
        ctx.$nextTick(() => {
            if (ctx.$refs && ctx.$refs.periodSelect) {
                ctx.$refs.periodSelect.value = ctx.period;
            }
            if (typeof ctx.recalc === 'function') {
                ctx.recalc();
            }
        });
    },

    /**
     * Hitung start_date efektif untuk Export transaksi agar 100% sama dengan data yang tampil di tabel.
     */
    effectiveExportStartDate(ctx) {
        if (ctx.startDate) return ctx.startDate;
        if (ctx.loadedPeriod !== 'all' && ctx.loadedFrom) return ctx.loadedFrom;
        return '';
    }
};

window.Alpine = Alpine;

Alpine.start();