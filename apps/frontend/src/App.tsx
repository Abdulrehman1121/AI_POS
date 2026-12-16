import GuestWorkspace from './GuestWorkspace'
import StaffWorkspace from './StaffWorkspace'

export default function App() {
  const table = new URLSearchParams(location.search).get('table')
  return table ? <GuestWorkspace key={table} qr={table} /> : <StaffWorkspace />
}
