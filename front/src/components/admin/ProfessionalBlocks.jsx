import React, { useEffect, useState } from "react";
import { api } from "../../services/api";

// The API speaks "Y-m-d H:i"; <input type="datetime-local"> speaks "Y-m-dTH:i".
const toApi = value => value.replace("T", " ");
const toInput = value => value.replace(" ", "T");

const emptyForm = { starts_at: "", ends_at: "", reason: "" };

const ProfessionalBlocks = ({ professionalId }) => {
    const [blocks, setBlocks] = useState([]);
    const [loading, setLoading] = useState(false);
    const [form, setForm] = useState(emptyForm);
    const [error, setError] = useState("");

    useEffect(() => {
        let active = true;
        void Promise.resolve().then(async () => {
            setLoading(true);
            try {
                const data = await api.adminGetBlocks(professionalId);
                if (active) setBlocks(data);
            } catch (err) {
                if (active) setError(err.message || "Erro ao carregar bloqueios.");
            } finally {
                if (active) setLoading(false);
            }
        });
        return () => {
            active = false;
        };
    }, [professionalId]);

    function fillWholeDay() {
        const day = form.starts_at.slice(0, 10);
        if (!day) {
            setError("Escolha o início para preencher o dia inteiro.");
            return;
        }
        setError("");
        setForm({ ...form, starts_at: `${day}T00:00`, ends_at: `${day}T23:59` });
    }

    async function handleSubmit(e) {
        e.preventDefault();
        setError("");
        try {
            const created = await api.adminCreateBlock(professionalId, {
                starts_at: toApi(form.starts_at),
                ends_at: toApi(form.ends_at),
                reason: form.reason || null,
            });
            setBlocks(current => [...current, created].sort((a, b) => a.starts_at.localeCompare(b.starts_at)));
            setForm(emptyForm);
        } catch (err) {
            const ids = err.booking_ids?.length ? ` (agendamentos: ${err.booking_ids.join(", ")})` : "";
            setError((err.message || "Erro ao salvar o bloqueio.") + ids);
        }
    }

    async function handleDelete(blockId) {
        if (!window.confirm("Excluir este bloqueio?")) return;
        setError("");
        try {
            await api.adminDeleteBlock(professionalId, blockId);
            setBlocks(current => current.filter(block => block.id !== blockId));
        } catch (err) {
            setError(err.message || "Erro ao excluir o bloqueio.");
        }
    }

    return (
        <div className="card" style={{ overflowX: "auto", marginTop: 16 }}>
            <div style={{ padding: 16 }}>
                <strong style={{ fontSize: 14 }}>Folgas e bloqueios</strong>
            </div>

            <form onSubmit={handleSubmit} style={{ padding: "0 16px 16px", display: "flex", gap: 12, flexWrap: "wrap", alignItems: "flex-end" }}>
                <div>
                    <label style={{ display: "block", fontSize: 12 }}>Início</label>
                    <input
                        type="datetime-local"
                        className="input"
                        aria-label="Início do bloqueio"
                        value={form.starts_at}
                        onChange={e => setForm({ ...form, starts_at: e.target.value })}
                        required
                    />
                </div>
                <div>
                    <label style={{ display: "block", fontSize: 12 }}>Fim</label>
                    <input
                        type="datetime-local"
                        className="input"
                        aria-label="Fim do bloqueio"
                        value={form.ends_at}
                        onChange={e => setForm({ ...form, ends_at: e.target.value })}
                        required
                    />
                </div>
                <div>
                    <label style={{ display: "block", fontSize: 12 }}>Motivo</label>
                    <input
                        type="text"
                        className="input"
                        aria-label="Motivo do bloqueio"
                        maxLength={255}
                        value={form.reason}
                        onChange={e => setForm({ ...form, reason: e.target.value })}
                    />
                </div>
                <button type="button" className="btn btn-outline" onClick={fillWholeDay}>
                    Dia inteiro
                </button>
                <button type="submit" className="btn btn-primary">
                    Bloquear
                </button>
            </form>

            {error && <p style={{ padding: "0 16px 16px", color: "red", fontSize: 13 }}>{error}</p>}

            {loading ? (
                <p style={{ padding: 16, color: "var(--muted)", fontSize: 13 }}>Carregando...</p>
            ) : blocks.length === 0 ? (
                <p style={{ padding: 16, color: "var(--muted)", fontSize: 13 }}>Nenhum bloqueio cadastrado.</p>
            ) : (
                <table style={{ width: "100%", borderCollapse: "collapse" }}>
                    <thead>
                        <tr style={{ textAlign: "left", borderBottom: "1px solid var(--border)" }}>
                            <th style={{ padding: 12 }}>Início</th>
                            <th style={{ padding: 12 }}>Fim</th>
                            <th style={{ padding: 12 }}>Motivo</th>
                            <th style={{ padding: 12 }}>Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        {blocks.map(block => (
                            <tr key={block.id} style={{ borderBottom: "1px solid var(--border)" }}>
                                <td style={{ padding: 12 }}>{toInput(block.starts_at).replace("T", " ")}</td>
                                <td style={{ padding: 12 }}>{toInput(block.ends_at).replace("T", " ")}</td>
                                <td style={{ padding: 12 }}>{block.reason || "-"}</td>
                                <td style={{ padding: 12 }}>
                                    <button
                                        className="btn btn-outline"
                                        style={{ padding: "4px 8px", fontSize: 12, color: "red" }}
                                        onClick={() => handleDelete(block.id)}
                                    >
                                        Excluir
                                    </button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </div>
    );
};

export default ProfessionalBlocks;
