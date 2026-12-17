import React, { useEffect, useState } from "react";
import { api } from "../../services/api";
import "../../styles/sections.css";

function localDay(now = new Date()) {
    const month = String(now.getMonth() + 1).padStart(2, "0");
    const day = String(now.getDate()).padStart(2, "0");
    return `${now.getFullYear()}-${month}-${day}`;
}

const ProfessionalAgenda = () => {
    const [date, setDate] = useState(localDay);
    const [agenda, setAgenda] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState("");

    useEffect(() => {
        let cancelled = false;
        void Promise.resolve().then(async () => {
            if (cancelled) return;
            setLoading(true);
            setError("");
            try {
                const data = await api.professionalGetAgenda(date);
                if (!cancelled) setAgenda(data);
            } catch (err) {
                if (!cancelled) {
                    setError(err?.message || "Erro ao carregar a agenda.");
                    setAgenda(null);
                }
            } finally {
                if (!cancelled) setLoading(false);
            }
        });
        return () => {
            cancelled = true;
        };
    }, [date]);

    const bookings = agenda?.bookings ?? [];
    const blocks = agenda?.blocks ?? [];

    return (
        <section className="section">
            <div className="container">
                <h2 className="section-title">Minha agenda{agenda?.professional ? ` - ${agenda.professional.name}` : ""}</h2>
                <label style={{ display: "block", marginBottom: 24 }}>
                    Data
                    <input
                        aria-label="Data"
                        type="date"
                        value={date}
                        onChange={(event) => setDate(event.target.value)}
                        style={{ display: "block", marginTop: 8 }}
                    />
                </label>
                {loading && <p>Carregando agenda...</p>}
                {error && <p role="alert">{error}</p>}
                {!loading && !error && bookings.length === 0 && blocks.length === 0 && (
                    <p>Nenhum agendamento neste dia.</p>
                )}
                {!loading && !error && blocks.map((block) => (
                    <p key={`block-${block.id}`} style={{ marginTop: 12 }}>
                        Bloqueio: {block.starts_at} até {block.ends_at}
                        {block.reason ? ` - ${block.reason}` : ""}
                    </p>
                ))}
                {!loading && !error && bookings.map((booking) => (
                    <div key={booking.id} className="card" style={{ padding: 16, marginTop: 12 }}>
                        <div style={{ display: "flex", gap: 12, flexWrap: "wrap", alignItems: "center" }}>
                            <strong>{booking.time}</strong>
                            <span>{booking.status}</span>
                            <span>{booking.service_name}</span>
                            <span>{booking.client_name}</span>
                            <small>{booking.client_email}</small>
                        </div>
                    </div>
                ))}
            </div>
        </section>
    );
};

export default ProfessionalAgenda;
