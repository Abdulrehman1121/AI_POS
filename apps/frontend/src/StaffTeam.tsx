import { useCallback, useEffect, useState } from 'react'
import { api, errorMessage } from './api'

type Team = {
  members: { id: number; name: string; email: string; is_active: boolean; role: { name: string } }[]
  roles: { name: string; slug: string }[]
}

export default function StaffTeam({ token }: { token: string }) {
  const [team, setTeam] = useState<Team>()
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  const [reset, setReset] = useState<number>()

  const refresh = useCallback(async () => {
    setTeam(await api<Team>('/staff/team', token, undefined, AbortSignal.timeout(8000)))
  }, [token])
  useEffect(() => {
    void Promise.resolve().then(refresh).catch((error: unknown) => setMessage(errorMessage(error)))
  }, [refresh])

  async function run(operation: () => Promise<void>, success: string) {
    setBusy(true)
    setMessage('')
    try {
      await operation()
      await refresh()
      setMessage(success)
    } catch (error) { setMessage(errorMessage(error)) }
    finally { setBusy(false) }
  }

  return <section>
    {message && <p role="status" className="notice">{message}</p>}
    <form className="panel" onSubmit={(event) => {
      event.preventDefault()
      const form = event.currentTarget
      const fields = new FormData(form)
      void run(async () => {
        await api('/staff/team', token, Object.fromEntries(fields), AbortSignal.timeout(8000))
        form.reset()
      }, 'Staff account created.')
    }}>
      <h2>Add staff member</h2>
      <label>Name<input name="name" required maxLength={120} autoComplete="off" /></label>
      <label>Email<input name="email" type="email" required autoComplete="off" /></label>
      <label>Role<select aria-label="Staff role" name="role" required>
        <option value="">Select role</option>
        {team?.roles.map((role) => <option key={role.slug} value={role.slug}>{role.name}</option>)}
      </select></label>
      <label>Initial password<input type="password" name="password" minLength={12} required autoComplete="new-password" /></label>
      <button disabled={busy || !team} className="primary">Create account</button>
    </form>
    <div className="staff-cards">{team?.members.map((member) => <article key={member.id}>
      <h2>{member.name}</h2><p>{member.email} · {member.role.name}</p>
      <p>{member.is_active ? 'Active' : 'Inactive'}</p>
      <div className="staff-actions">
        <button disabled={busy} onClick={() => {
          if (member.is_active && !window.confirm(`Revoke access for ${member.name} and end their active sign-ins?`)) return
          void run(async () => {
            await api(`/staff/team/${member.id}/access`, token, { active: !member.is_active }, AbortSignal.timeout(8000))
          }, member.is_active ? 'Access revoked.' : 'Access restored.')
        }}>{member.is_active ? 'Revoke access' : 'Restore access'}</button>
        <button disabled={busy} onClick={() => setReset(reset === member.id ? undefined : member.id)}>Reset password</button>
      </div>
      {reset === member.id && <form onSubmit={(event) => {
        event.preventDefault()
        const password = new FormData(event.currentTarget).get('password')
        void run(async () => {
          await api(`/staff/team/${member.id}/password`, token, { password }, AbortSignal.timeout(8000))
          setReset(undefined)
        }, 'Password reset and prior sign-ins revoked.')
      }}>
        <label>New password<input type="password" name="password" minLength={12} required autoComplete="new-password" /></label>
        <button className="primary" disabled={busy}>Save new password</button>
      </form>}
    </article>)}</div>
  </section>
}
