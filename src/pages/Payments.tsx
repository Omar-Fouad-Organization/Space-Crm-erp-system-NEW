import {all as apiAll,save as apiSave} from '@/services/laravelClient';
import {cairoDate} from '@/lib/accountingDate';
import {amountBreakdown,installmentTiming,moneyLabel as formatCurrency,moneyGroups,totalsLabel} from '@/lib/commercialViews';
import {exportCsv} from '@/crm/api';
import {useNavigate} from 'react-router-dom';
import {useAuth} from '@/contexts/AuthContext';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from "@/components/ui/dialog";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { useState, useEffect } from "react";
import { useToast } from "@/hooks/use-toast";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import {
  CreditCard,
  Plus,
  Search,
  Filter,
  MoreHorizontal,
  Calendar,
  AlertTriangle,
  CheckCircle,
  Clock,
  Eye,
  Download,
  RefreshCw,
  TrendingUp,
  Activity,
  Receipt,
  PieChart,
  BarChart3,
  ArrowUpRight,
  Timer,
  Bell,
  Flag,
  XCircle,
  PlayCircle,
} from "lucide-react";

interface Payment {
  id: string;
  payment_number: string;
  invoice_number?: string;
  client_id: string;
  client_name: string;
  deal_id?: string;
  deal_name?: string;
  deal_type?: string;
  total_amount: number;
  paid_amount: number;
  remaining_amount: number;
  currency: string;
  payment_status: 'Pending' | 'Processing' | 'Completed' | 'Partial' | 'Failed' | 'Cancelled' | 'Refunded';
  payment_method?: string;
  due_date?: string;
  payment_date?: string;
  transaction_id?: string;
  reference_number?: string;
  notes?: string;
  description?: string;
  tags?: string[];
  created_at: string;
  updated_at: string;
}

interface PaymentSchedule {
  payment_schedule_id: string;
  id: string;
  paid_amount: number;
  credit_amount: number;
  remaining_amount: number;
  won?: boolean;
  deal_id: string;
  deal_number: string;
  deal_title: string;
  client_name: string;
  payment_name: string;
  scheduled_amount: string;
  currency: string;
  due_date?: string;
  paid_date?: string;
  payment_status: 'Pending' | 'Paid' | 'Overdue' | 'Cancelled';
  payment_method?: string;
  urgency_status?: string;
  days_until_due?: number;
  payment_description?: string;
  notes?: string;
}

const blankReceipt = {
  payment_schedule_id:'', name:'', paid_date:'', amount:'', method:'', invoice_number:'', description:'', notes:'', tags:'',
};

const Payments = () => {
  const { toast } = useToast();
  const {can} = useAuth();
  const navigate = useNavigate();
  const schedulesVisible = can('payment_schedules.view');
  const canRecord = schedulesVisible && can('payments.create');
  const [searchTerm, setSearchTerm] = useState("");
  const [statusFilter, setStatusFilter] = useState("all-status");
  const [methodFilter, setMethodFilter] = useState("all-methods");
  const [urgencyFilter, setUrgencyFilter] = useState("all-urgency");
  const [dateFilter, setDateFilter] = useState("all-dates");
  const [payments, setPayments] = useState<Payment[]>([]);
  const [paymentSchedules, setPaymentSchedules] = useState<PaymentSchedule[]>([]);
  const [loading, setLoading] = useState(true);
  const [viewMode, setViewMode] = useState<'schedules' | 'payments' | 'analytics'> (schedulesVisible ? 'schedules' : 'payments');
  const [showCreateDialog, setShowCreateDialog] = useState(false);
  const [receipt,setReceipt] = useState(blankReceipt);
  const [saving,setSaving] = useState(false);
  const [detail,setDetail] = useState<PaymentSchedule | Payment | null>(null);
  const [loadError,setLoadError] = useState('');
  const showSchedules = (status='all-status',urgency='all-urgency') => {
    setSearchTerm('');
    setStatusFilter(status);
    setUrgencyFilter(urgency);
    setDateFilter('all-dates');
  };
  const selectView = (value:typeof viewMode) => {
    setStatusFilter('all-status');
    setMethodFilter('all-methods');
    setViewMode(value);
  };

  const loadData = async () => {
    setLoading(true);
    setLoadError('');
    try {
      const [schedules,receipts,deals] = await Promise.all([
        schedulesVisible ? apiAll('payment_schedules') : [],
        apiAll('payments'),
        can('deals.view') ? apiAll('deals') : []
      ]);
      const byDeal = new Map(deals.map(d=>[String(d.id), d] as const));
      const today = cairoDate();
      setPaymentSchedules(schedules.map(row=>{
        const deal = byDeal.get(String(row.deal_id));
        const item = {...row, won:deal ? deal.stage==='closed_won' : undefined,
          client_name:deal?.client_name || row.client_name};
        return {...item, ...installmentTiming(item,today)} as PaymentSchedule;
      }));
      setPayments(receipts.map(row=>{
        const deal = byDeal.get(String(row.deal_id));
        return {...row, client_name:deal?.client_name || row.client_name, deal_name:deal?.title || row.deal_name} as Payment;
      }));
    } catch(error) {
      setLoadError((error as Error).message || 'Unable to load payments');
    } finally {setLoading(false);}
  };
  useEffect(()=>{void loadData();},[]);

  const eligible = paymentSchedules.filter(s=>s.won!==false && s.remaining_amount>0 && s.payment_status!=='Paid');
  const installment = eligible.find(s=>s.payment_schedule_id===receipt.payment_schedule_id);
  const openReceipt = (schedule?:PaymentSchedule) => {
    setReceipt({...blankReceipt, paid_date:cairoDate(), name:'PAY-'+crypto.randomUUID(),
      payment_schedule_id:schedule?.payment_schedule_id || ''});
    setShowCreateDialog(true);
  };

  const handleCreatePayment = async (event:React.FormEvent) => {
    event.preventDefault();
    if(!installment || saving || !canRecord || !receipt.method) return;
    setSaving(true);
    try {
      await apiSave('payments',{...receipt,tags:receipt.tags.split(',').map(t=>t.trim()).filter(Boolean)});
      setShowCreateDialog(false);
      toast({title:'Receipt recorded'});
      await loadData();
    } catch(error) {
      toast({title:'Unable to record receipt',description:(error as Error).message,variant:'destructive'});
    } finally {setSaving(false);}
  };

  const handleExportPayments = () => viewMode==='schedules'
    ? exportCsv('installment-register',filteredPaymentSchedules,['deal_title','client_name','payment_name','scheduled_amount','currency','due_date','payment_status','paid_amount','credit_amount','remaining_amount'])
    : exportCsv('payments',filteredPayments,['payment_number','invoice_number','deal_name','client_name','payment_date','payment_method','total_amount','currency','notes']);

  // Filter functions
  const filteredPaymentSchedules = paymentSchedules.filter(payment => {
    const matchesSearch = !searchTerm ||
      payment.client_name?.toLowerCase().includes(searchTerm.toLowerCase()) ||
      payment.deal_number?.toLowerCase().includes(searchTerm.toLowerCase()) ||
      payment.deal_title?.toLowerCase().includes(searchTerm.toLowerCase()) ||
      payment.payment_name?.toLowerCase().includes(searchTerm.toLowerCase());

    const matchesStatus = statusFilter === "all-status" || payment.payment_status === statusFilter;
    const matchesUrgency = urgencyFilter === "all-urgency" || payment.urgency_status === urgencyFilter;

    const days = payment.days_until_due;
    const matchesDate = dateFilter==='all-dates' || (days!=null && (
      dateFilter==='overdue' ? payment.payment_status==='Overdue' :
      days>=0 && days<=(dateFilter==='due-today' ? 0 : dateFilter==='due-week' ? 7 : 30)
    ));

    return matchesSearch && matchesStatus && matchesUrgency && matchesDate;
  });

  const filteredPayments = payments.filter(payment => {
    const matchesSearch = !searchTerm ||
      payment.client_name?.toLowerCase().includes(searchTerm.toLowerCase()) ||
      payment.payment_number?.toLowerCase().includes(searchTerm.toLowerCase()) ||
      payment.invoice_number?.toLowerCase().includes(searchTerm.toLowerCase()) ||
      payment.deal_name?.toLowerCase().includes(searchTerm.toLowerCase());

    const matchesStatus = statusFilter === "all-status" || payment.payment_status === statusFilter;
    const matchesMethod = methodFilter === "all-methods" || payment.payment_method === methodFilter;

    return matchesSearch && matchesStatus && matchesMethod;
  });

  // Calculate statistics
  const scheduleStats = {
    total: paymentSchedules.length,
    paid: paymentSchedules.filter(p => p.payment_status === 'Paid').length,
    pending: paymentSchedules.filter(p => p.payment_status === 'Pending').length,
    overdue: paymentSchedules.filter(p => p.urgency_status === 'Overdue').length,
    dueSoon: paymentSchedules.filter(p => p.urgency_status === 'Due Soon').length,
    upcoming: paymentSchedules.filter(p => p.urgency_status === 'Upcoming').length,
    totalAmount: totalsLabel(moneyGroups(paymentSchedules,'scheduled_amount')),
    paidAmount: totalsLabel(moneyGroups(paymentSchedules.filter(s=>s.payment_status==='Paid'),'scheduled_amount')),
    pendingAmount: totalsLabel(moneyGroups(paymentSchedules.filter(s=>s.payment_status==='Pending'),'remaining_amount')),
  };
  const scheduleTotals=paymentSchedules.filter(s=>s.won!==false);
  const metrics = [
    ['Receipts',payments.length],
    ['Gross receipts',totalsLabel(moneyGroups(payments,'total_amount'))],
    ...(schedulesVisible ? [
      ['Net collected', totalsLabel(moneyGroups(scheduleTotals,'paid_amount'))],
      ['Credits', totalsLabel(moneyGroups(scheduleTotals,'credit_amount'))],
      ['Outstanding',totalsLabel(moneyGroups(scheduleTotals,'remaining_amount'))],
      ['Overdue',totalsLabel(moneyGroups(scheduleTotals.filter(s=>s.payment_status==='Overdue'),'remaining_amount'))],
    ] : []),
  ];
  const reports = viewMode!=='analytics' ? [] : [
    {title:'Gross receipts by month',rows:amountBreakdown(payments,p=>p.payment_date?.slice(0,7),'total_amount')},
    {title:'Gross receipts by method',rows:amountBreakdown(payments,p=>p.payment_method,'total_amount')},
    ...(schedulesVisible ? [
      {title:'Net collections by installment status',rows:amountBreakdown(scheduleTotals,s=>s.payment_status,'paid_amount')},
      {title:'Outstanding by due month',rows:amountBreakdown(scheduleTotals.filter(s=>s.remaining_amount>0),s=>s.due_date?.slice(0,7),'remaining_amount')},
    ] : []),
  ];

  const formatDate = (dateString: string) => {
    if (!dateString) return 'Not set';
    return new Date(dateString.slice(0,10)+'T00:00:00Z').toLocaleDateString('en-US', {timeZone:'UTC',
      year: 'numeric',
      month: 'short',
      day: 'numeric'
    });
  };

  const getStatusIcon = (status: string) => {
    switch (status) {
      case 'Completed': case 'Paid': return <CheckCircle className="h-3 w-3 mr-1" />;
      case 'Pending': return <Clock className="h-3 w-3 mr-1" />;
      case 'Processing': return <PlayCircle className="h-3 w-3 mr-1" />;
      case 'Partial': return <PieChart className="h-3 w-3 mr-1" />;
      case 'Failed': return <XCircle className="h-3 w-3 mr-1" />;
      case 'Cancelled': return <XCircle className="h-3 w-3 mr-1" />;
      case 'Overdue': return <AlertTriangle className="h-3 w-3 mr-1" />;
      default: return <Clock className="h-3 w-3 mr-1" />;
    }
  };

  const getStatusColor = (status: string) => {
    switch (status) {
      case 'Completed': case 'Paid': return 'bg-green-100 text-green-800 border-green-200';
      case 'Pending': return 'bg-orange-100 text-orange-800 border-orange-200';
      case 'Processing': return 'bg-blue-100 text-blue-800 border-blue-200';
      case 'Partial': return 'bg-yellow-100 text-yellow-800 border-yellow-200';
      case 'Failed': return 'bg-red-100 text-red-800 border-red-200';
      case 'Cancelled': return 'bg-red-100 text-red-800 border-red-200';
      case 'Overdue': return 'bg-red-100 text-red-800 border-red-200';
      default: return 'bg-gray-100 text-gray-800 border-gray-200';
    }
  };

  const getUrgencyColor = (urgency: string) => {
    switch (urgency) {
      case 'Overdue': return 'bg-red-100 text-red-800 border-red-200';
      case 'Due Soon': return 'bg-yellow-100 text-yellow-800 border-yellow-200';
      case 'Upcoming': return 'bg-blue-100 text-blue-800 border-blue-200';
      case 'Future': return 'bg-gray-100 text-gray-800 border-gray-200';
      case 'Completed': return 'bg-green-100 text-green-800 border-green-200';
      default: return 'bg-gray-100 text-gray-800 border-gray-200';
    }
  };

  if(loadError) return <div role="alert">{loadError} <Button onClick={loadData}>Retry</Button></div>;
  if (loading) {
    return (
      <div className="space-y-6">
        <div className="flex items-center justify-between">
          <div className="h-8 bg-gray-200 animate-pulse rounded w-64" />
          <div className="h-8 bg-gray-200 animate-pulse rounded w-32" />
        </div>
        <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-4">
          {[...Array(3)].map((_, i) => (
            <div key={i} className="h-24 bg-gray-200 animate-pulse rounded" />
          ))}
        </div>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
          {[...Array(6)].map((_, i) => (
            <Card key={i}>
              <CardContent className="p-6">
                <div className="h-4 bg-gray-200 animate-pulse rounded mb-2" />
                <div className="h-8 bg-gray-200 animate-pulse rounded" />
              </CardContent>
            </Card>
          ))}
        </div>
      </div>
    );
  }

  return (
    <div className="space-y-6">

      {/* Header */}
      <div className="flex items-center justify-between">

        <div>

          <h1 className="text-3xl font-bold tracking-tight">
            <CreditCard className="inline-block h-8 w-8 mr-3 text-green-600" />
            Payment Management
          </h1>

          <p className="text-muted-foreground mt-2">
            {viewMode === 'schedules'
              ? 'Track payment schedules from deals for financial planning'
              : viewMode === 'payments'
              ? 'Track payments, invoices, and financial transactions'
              : 'Analyze payment trends and financial performance'
            }
          </p>

        </div>

        <div className="flex flex-wrap items-center gap-3">

          {/* View Mode Toggle */}
          <div className="flex items-center space-x-1 bg-gray-100 rounded-lg p-1">
            {schedulesVisible && <Button
              variant={viewMode === 'schedules' ? 'default' : 'ghost'}
              size="sm"
              onClick={() => selectView('schedules')}
              className="text-xs"
            >
              <Calendar className="h-3 w-3 mr-1" />
              Schedules
            </Button>}
            <Button
              variant={viewMode === 'payments' ? 'default' : 'ghost'}
              size="sm"
              onClick={() => selectView('payments')}
              className="text-xs"
            >
              <CreditCard className="h-3 w-3 mr-1" />
              Payments
            </Button>
            <Button
              variant={viewMode === 'analytics' ? 'default' : 'ghost'}
              size="sm"
              onClick={() => selectView('analytics')}
              className="text-xs"
            >
              <BarChart3 className="h-3 w-3 mr-1" />
              Analytics
            </Button>
          </div>

          <Button onClick={loadData} variant="outline" size="sm">
            <RefreshCw className="h-4 w-4 mr-2" />
            Refresh
          </Button>
          {viewMode!=='analytics' && can((viewMode==='schedules'?'payment_schedules':'payments')+'.export') && <Button onClick={handleExportPayments} variant="outline" size="sm">
            <Download className="h-4 w-4 mr-2" />
            Export
          </Button>}
          {viewMode === 'payments' && canRecord && (
            <Button onClick={() => openReceipt()} className="bg-green-600 hover:bg-green-700 text-white">
              <Plus className="h-4 w-4 mr-2" />
              New Payment
            </Button>
          )}
        </div>

      </div>

      {/* Statistics Cards */}
      <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-4">

        {viewMode === 'schedules' ? (
          // Payment Schedules Statistics
          <>
            <Card className="cursor-pointer hover:shadow-md transition-shadow" onClick={() => showSchedules('all-status')}>
              <CardContent className="p-4">
                <div className="flex items-center space-x-2">
                  <Calendar className="h-4 w-4 text-blue-600" />
                  <div>
                    <p className="text-sm font-medium text-muted-foreground">
                      Total Schedules
                    </p>
                    <p className="text-2xl font-bold">
                      {scheduleStats.total}
                    </p>
                    <p className="text-xs text-muted-foreground">
                      {scheduleStats.totalAmount}
                    </p>
                  </div>
                  <Activity className="h-4 w-4 text-blue-600 ml-auto" />
                </div>
              </CardContent>
            </Card>
            <Card className="cursor-pointer hover:shadow-md transition-shadow" onClick={() => showSchedules('Paid')}>
              <CardContent className="p-4">
                <div className="flex items-center space-x-2">
                  <CheckCircle className="h-4 w-4 text-green-600" />
                  <div>
                    <p className="text-sm font-medium text-muted-foreground">
                      Paid
                    </p>
                    <p className="text-2xl font-bold">
                      {scheduleStats.paid}
                    </p>
                    <p className="text-xs text-muted-foreground">
                      {scheduleStats.paidAmount}
                    </p>
                  </div>
                  <TrendingUp className="h-4 w-4 text-green-600 ml-auto" />
                </div>
              </CardContent>
            </Card>
            <Card className="cursor-pointer hover:shadow-md transition-shadow" onClick={() => showSchedules('Pending')}>
              <CardContent className="p-4">
                <div className="flex items-center space-x-2">
                  <Clock className="h-4 w-4 text-orange-600" />
                  <div>
                    <p className="text-sm font-medium text-muted-foreground">
                      Pending
                    </p>
                    <p className="text-2xl font-bold">
                      {scheduleStats.pending}
                    </p>
                    <p className="text-xs text-muted-foreground">
                      {scheduleStats.pendingAmount}
                    </p>
                  </div>
                  <Timer className="h-4 w-4 text-orange-600 ml-auto" />
                </div>
              </CardContent>
            </Card>
            <Card className="cursor-pointer hover:shadow-md transition-shadow" onClick={() => showSchedules('all-status','Overdue')}>
              <CardContent className="p-4">
                <div className="flex items-center space-x-2">
                  <AlertTriangle className="h-4 w-4 text-red-600" />
                  <div>
                    <p className="text-sm font-medium text-muted-foreground">
                      Overdue
                    </p>
                    <p className="text-2xl font-bold">
                      {scheduleStats.overdue}
                    </p>
                    <p className="text-xs text-muted-foreground">
                      Needs Attention
                    </p>
                  </div>
                  <Flag className="h-4 w-4 text-red-600 ml-auto" />
                </div>
              </CardContent>
            </Card>
            <Card className="cursor-pointer hover:shadow-md transition-shadow" onClick={() => showSchedules('all-status','Due Soon')}>
              <CardContent className="p-4">
                <div className="flex items-center space-x-2">
                  <Bell className="h-4 w-4 text-yellow-600" />
                  <div>
                    <p className="text-sm font-medium text-muted-foreground">
                      Due Soon
                    </p>
                    <p className="text-2xl font-bold">
                      {scheduleStats.dueSoon}
                    </p>
                    <p className="text-xs text-muted-foreground">
                      Next 7 Days
                    </p>
                  </div>
                  <Timer className="h-4 w-4 text-yellow-600 ml-auto" />
                </div>
              </CardContent>
            </Card>
            <Card className="cursor-pointer hover:shadow-md transition-shadow" onClick={() => showSchedules('all-status','Upcoming')}>
              <CardContent className="p-4">
                <div className="flex items-center space-x-2">
                  <Calendar className="h-4 w-4 text-blue-600" />
                  <div>
                    <p className="text-sm font-medium text-muted-foreground">
                      Upcoming
                    </p>
                    <p className="text-2xl font-bold">
                      {scheduleStats.upcoming}
                    </p>
                    <p className="text-xs text-muted-foreground">
                      Days 8-30
                    </p>
                  </div>
                  <ArrowUpRight className="h-4 w-4 text-blue-600 ml-auto" />
                </div>
              </CardContent>
            </Card>
          </>
        ) : metrics.map(([name,value])=>(
          <Card key={name}><CardContent className="p-4">
            <p className="text-sm font-medium text-muted-foreground">{name}</p>
            <p className="text-lg font-bold break-words">{value}</p>
          </CardContent></Card>
        ))}
      </div>

      {/* Main Content */}
      <Tabs value={viewMode} onValueChange={mode=>selectView(mode as typeof viewMode)} className="w-full">
        <TabsList className={schedulesVisible?'grid w-full grid-cols-3':'grid w-full grid-cols-2'}>
          {schedulesVisible && <TabsTrigger value="schedules">Payment Schedules</TabsTrigger>}
          <TabsTrigger value="payments">Payments</TabsTrigger>
          <TabsTrigger value="analytics">Analytics</TabsTrigger>
        </TabsList>
        <TabsContent value="schedules" className="space-y-4">
          {/* Filters */}
          <Card>
            <CardContent className="p-6">
              <div className="flex flex-col lg:flex-row gap-4">

                <div className="flex-1">
                  <div className="relative">
                    <Search className="absolute left-3 top-1/2 transform -translate-y-1/2 h-4 w-4 text-muted-foreground" />
                    <Input
                      placeholder="Search payment schedules..."
                      value={searchTerm}
                      onChange={(e) => setSearchTerm(e.target.value)}
                      className="pl-10"
                    />
                  </div>
                </div>

                <div className="flex flex-col sm:flex-row gap-2">
                  <Select value={statusFilter} onValueChange={setStatusFilter}>
                    <SelectTrigger className="w-full sm:w-[180px]">
                      <CheckCircle className="h-4 w-4 mr-2" />
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="all-status">All Status</SelectItem>
                      <SelectItem value="Pending">Pending</SelectItem>
                      <SelectItem value="Paid">Paid</SelectItem>
                      <SelectItem value="Overdue">Overdue</SelectItem>
                    </SelectContent>
                  </Select>
                  <Select value={urgencyFilter} onValueChange={setUrgencyFilter}>
                    <SelectTrigger className="w-full sm:w-[180px]">
                      <AlertTriangle className="h-4 w-4 mr-2" />
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="all-urgency">All Urgency</SelectItem>
                      <SelectItem value="Overdue">Overdue</SelectItem>
                      <SelectItem value="Due Soon">Due Soon</SelectItem>
                      <SelectItem value="Upcoming">Upcoming</SelectItem>
                      <SelectItem value="Future">Future</SelectItem>
                    </SelectContent>
                  </Select>
                  <Select value={dateFilter} onValueChange={setDateFilter}>
                    <SelectTrigger className="w-full sm:w-[180px]">
                      <Calendar className="h-4 w-4 mr-2" />
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="all-dates">All Dates</SelectItem>
                      <SelectItem value="overdue">Overdue</SelectItem>
                      <SelectItem value="due-today">Due Today</SelectItem>
                      <SelectItem value="due-week">Due This Week</SelectItem>
                      <SelectItem value="due-month">Due This Month</SelectItem>
                    </SelectContent>
                  </Select>
                </div>

              </div>
            </CardContent>
          </Card>
          {/* Payment Schedules List */}
          <div className="space-y-4">

            {filteredPaymentSchedules.length === 0 ? (
              <Card>
                <CardContent className="p-12 text-center">
                  <Calendar className="h-12 w-12 text-muted-foreground mx-auto mb-4" />
                  <h3 className="text-lg font-semibold mb-2">
                    {paymentSchedules.length === 0 ? "No Payment Schedules Found" : "No Matching Payment Schedules"}
                  </h3>
                  <p className="text-muted-foreground mb-4">
                    {paymentSchedules.length === 0
                      ? "Payment schedules from deals will appear here for financial tracking"
                      : "Try adjusting your search criteria or filters"
                    }
                  </p>
                </CardContent>
              </Card>
            ) : (
              filteredPaymentSchedules.map((schedule) => (
                <Card key={schedule.payment_schedule_id} className="overflow-hidden">
                  <CardContent className="p-0">
                    <div className="p-6">

                      <div className="flex items-start justify-between mb-4">

                        <div className="flex items-center space-x-3">

                          <div className="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center">
                            <CreditCard className="h-6 w-6 text-green-600" />
                          </div>

                          <div>

                            <div className="flex items-center space-x-2 mb-1">
                              <h3 className="text-lg font-semibold">
                                {schedule.deal_number}
                              </h3>
                              <Badge className={getStatusColor(schedule.payment_status)}>
                                {getStatusIcon(schedule.payment_status)}
                                {schedule.payment_status}
                              </Badge>
                              {schedule.payment_status !== 'Paid' && schedule.urgency_status && (
                                <Badge className={getUrgencyColor(schedule.urgency_status)}>
                                  {schedule.urgency_status === 'Overdue' && <AlertTriangle className="h-3 w-3 mr-1" />}
                                  {schedule.urgency_status === 'Due Soon' && <Bell className="h-3 w-3 mr-1" />}
                                  {schedule.urgency_status}
                                </Badge>
                              )}
                            </div>

                            <h4 className="text-xl font-semibold mb-1">{schedule.deal_title}</h4>
                            <p className="text-muted-foreground">{schedule.client_name} • {schedule.payment_name}</p>

                          </div>

                        </div>

                        <DropdownMenu modal={false}>
                          <DropdownMenuTrigger asChild>
                            <Button variant="ghost" size="sm" aria-label="Installment actions">
                              <MoreHorizontal className="h-4 w-4" />
                            </Button>
                          </DropdownMenuTrigger>
                          <DropdownMenuContent align="end">
                            <DropdownMenuLabel>Actions</DropdownMenuLabel>
                            {canRecord && schedule.won!==false && schedule.remaining_amount>0 && <DropdownMenuItem onClick={()=>openReceipt(schedule)}>
                              <CheckCircle className="h-4 w-4 mr-2" /> Record receipt
                            </DropdownMenuItem>}
                            <DropdownMenuItem onClick={()=>setDetail(schedule)}><Eye className="h-4 w-4 mr-2" /> View Details</DropdownMenuItem>
                          </DropdownMenuContent>
                        </DropdownMenu>
                      </div>

                      <div className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">

                        <div>
                          <span className="font-medium">Amount</span>
                          <div className="text-lg font-bold text-green-600">
                            {formatCurrency(schedule.scheduled_amount, schedule.currency)}
                            <p className="text-sm text-muted-foreground">Outstanding {formatCurrency(schedule.remaining_amount, schedule.currency)}</p>
                          </div>
                        </div>

                        {schedule.payment_status === 'Paid' ? (
                          <div>
                            <span className="font-medium">Paid Date</span>
                            <div className="text-muted-foreground">
                              {schedule.paid_date ? formatDate(schedule.paid_date) : 'No receipt date'}
                            </div>
                          </div>
                        ) : (
                          <div>
                            <span className="font-medium">Due Date</span>
                            <div className="text-muted-foreground">
                              {schedule.due_date ? formatDate(schedule.due_date) : 'Not set'}
                            </div>
                          </div>
                        )}
                        <div>
                          <span className="font-medium">Payment Method</span>
                          <div className="text-muted-foreground">{schedule.payment_method || 'Not specified'}</div>
                        </div>

                        {schedule.payment_status !== 'Paid' && (
                          <div>
                            <span className="font-medium">Days Until Due</span>
                            <div className="text-muted-foreground">
                              {schedule.days_until_due !== null ?
                                (schedule.days_until_due < 0 ? `${Math.abs(schedule.days_until_due)} days overdue` :
                                 schedule.days_until_due === 0 ? 'Due today' :
                                 `${schedule.days_until_due} days`
                                ) : 'N/A'
                              }
                            </div>
                          </div>
                        )}
                      </div>

                      {schedule.payment_description && (
                        <div className="mt-4 p-3 bg-gray-50 rounded-lg">
                          <p className="text-sm text-muted-foreground">{schedule.payment_description}</p>
                        </div>
                      )}
                    </div>
                  </CardContent>
                </Card>
              ))
            )}
          </div>

        </TabsContent>
        <TabsContent value="payments" className="space-y-4">
          {/* Filters */}
          <Card>
            <CardContent className="p-6">
              <div className="flex flex-col lg:flex-row gap-4">

                <div className="flex-1">
                  <div className="relative">
                    <Search className="absolute left-3 top-1/2 transform -translate-y-1/2 h-4 w-4 text-muted-foreground" />
                    <Input
                      placeholder="Search payments..."
                      value={searchTerm}
                      onChange={(e) => setSearchTerm(e.target.value)}
                      className="pl-10"
                    />
                  </div>
                </div>

                <div className="flex flex-col sm:flex-row gap-2">
                  <Select value={statusFilter} onValueChange={setStatusFilter}>
                    <SelectTrigger className="w-full sm:w-[180px]">
                      <CheckCircle className="h-4 w-4 mr-2" />
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="all-status">All Status</SelectItem>
                      <SelectItem value="Completed">Completed</SelectItem>
                    </SelectContent>
                  </Select>
                  <Select value={methodFilter} onValueChange={setMethodFilter}>
                    <SelectTrigger className="w-full sm:w-[180px]">
                      <CreditCard className="h-4 w-4 mr-2" />
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="all-methods">All Methods</SelectItem>
                      <SelectItem value="Card">Card</SelectItem>
                      <SelectItem value="Bank Transfer">Bank Transfer</SelectItem>
                      <SelectItem value="Cheque">Cheque</SelectItem>
                      <SelectItem value="Cash">Cash</SelectItem>
                    </SelectContent>
                  </Select>
                </div>

              </div>
            </CardContent>
          </Card>
          {/* Payments List */}
          <div className="space-y-4">

            {filteredPayments.length === 0 ? (
              <Card>
                <CardContent className="p-12 text-center">
                  <CreditCard className="h-12 w-12 text-muted-foreground mx-auto mb-4" />
                  <h3 className="text-lg font-semibold mb-2">
                    {payments.length === 0 ? "No Payments Found" : "No Matching Payments"}
                  </h3>
                  <p className="text-muted-foreground mb-4">
                    {payments.length === 0
                      ? "Payments will appear here when transactions are processed"
                      : "Try adjusting your search criteria or filters"
                    }
                  </p>
                  {canRecord && <Button onClick={() => openReceipt()}>
                    <Plus className="h-4 w-4 mr-2" />
                    Create Payment
                  </Button>}
                </CardContent>
              </Card>
            ) : (
              filteredPayments.map((payment) => (
                <Card key={payment.id} className="overflow-hidden">
                  <CardContent className="p-0">
                    <div className="p-6">

                      <div className="flex items-start justify-between mb-4">

                        <div className="flex items-center space-x-3">

                          <div className="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center">
                            <CreditCard className="h-6 w-6 text-blue-600" />
                          </div>

                          <div>

                            <div className="flex items-center space-x-2 mb-1">
                              <h3 className="text-lg font-semibold">
                                {payment.payment_number}
                              </h3>
                              <Badge className={getStatusColor(payment.payment_status)}>
                                {getStatusIcon(payment.payment_status)}
                                {payment.payment_status}
                              </Badge>
                              {payment.tags && payment.tags.slice(0, 2).map((tag, index) => (
                                <Badge key={index} variant="outline" className="text-xs">
                                  {tag}
                                </Badge>
                              ))}
                            </div>

                            <h4 className="text-xl font-semibold mb-1">{payment.client_name}</h4>
                            <p className="text-muted-foreground">{payment.deal_name} • {payment.deal_type}</p>

                          </div>

                        </div>

                        <DropdownMenu modal={false}>
                          <DropdownMenuTrigger asChild>
                            <Button variant="ghost" size="sm" aria-label="Receipt actions">
                              <MoreHorizontal className="h-4 w-4" />
                            </Button>
                          </DropdownMenuTrigger>
                          <DropdownMenuContent align="end">
                            <DropdownMenuLabel>Actions</DropdownMenuLabel>
                            <DropdownMenuItem onClick={()=>setDetail(payment)}><Eye className="h-4 w-4 mr-2" /> View Details</DropdownMenuItem>
                            {can('workflow.view') && <DropdownMenuItem onClick={()=>navigate('/workspace?section=approvals')}>Approvals &amp; Corrections</DropdownMenuItem>}
                          </DropdownMenuContent>
                        </DropdownMenu>
                      </div>

                      <div className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">

                        <div>
                          <span className="font-medium">Total Amount</span>
                          <div className="text-lg font-bold text-green-600">
                            {formatCurrency(payment.total_amount || 0, payment.currency)}
                          </div>
                        </div>

                        <div>
                          <span className="font-medium">Paid Amount</span>
                          <div className="text-lg font-bold text-blue-600">
                            {formatCurrency(payment.paid_amount || 0, payment.currency)}
                          </div>
                        </div>

                        <div>
                          <span className="font-medium">Payment Date</span>
                          <div className="text-muted-foreground">{formatDate(payment.payment_date || '')}</div>
                        </div>

                        <div>
                          <span className="font-medium">Payment Method</span>
                          <div className="text-muted-foreground">{payment.payment_method || 'Not specified'}</div>
                        </div>

                      </div>

                      {payment.remaining_amount > 0 && (
                        <div className="mt-4 p-3 bg-yellow-50 rounded-lg border border-yellow-200">
                          <div className="flex items-center space-x-2">
                            <AlertTriangle className="h-4 w-4 text-yellow-600" />
                            <span className="text-sm font-medium text-yellow-800">
                              Remaining: {formatCurrency(payment.remaining_amount, payment.currency)}
                            </span>
                          </div>
                        </div>
                      )}
                      {payment.description && (
                        <div className="mt-4 p-3 bg-gray-50 rounded-lg">
                          <p className="text-sm text-muted-foreground">{payment.description}</p>
                        </div>
                      )}
                    </div>
                  </CardContent>
                </Card>
              ))
            )}
          </div>

        </TabsContent>
        <TabsContent value="analytics" className="grid gap-4 md:grid-cols-2">
          {reports.map(report=><Card key={report.title}>
            <CardHeader><CardTitle>{report.title}</CardTitle></CardHeader>
            <CardContent>{report.rows.length ? report.rows.map(row=>
              <div key={row.key} className="flex flex-wrap justify-between gap-2 border-b py-2">
                <span>{row.key} ({row.count})</span><strong>{row.total}</strong>
              </div>) : <p>No records available.</p>}</CardContent>
          </Card>)}
        </TabsContent>
      </Tabs>
      <Dialog open={!!detail} onOpenChange={open=>{if(!open)setDetail(null)}}>
        <DialogContent>
          <DialogHeader><DialogTitle>Payment details</DialogTitle></DialogHeader>
          {detail && <>
            {'payment_name' in detail ? <>
              <strong>{detail.payment_name}</strong>
              <p>{detail.deal_title}  /  {detail.client_name}</p>
              <p>Due {formatDate(detail.due_date)}  /  {formatCurrency(detail.scheduled_amount,detail.currency)}</p>
              <p>Net collected {formatCurrency(detail.paid_amount,detail.currency)}</p>
              <p>Credits {formatCurrency(detail.credit_amount,detail.currency)}</p>
              <p>Outstanding {formatCurrency(detail.remaining_amount,detail.currency)}</p>
            </> : <>
              <strong className="break-all">{detail.payment_number}</strong>
              <p>{detail.deal_name}  /  {detail.client_name}</p>
              <p>{detail.payment_method}  /  {formatDate(detail.payment_date)}  /  {formatCurrency(detail.total_amount,detail.currency)}</p>
              <p>{detail.description}</p>
            </>}
            <p className="whitespace-pre-wrap break-words">{detail.notes}</p>
            {detail.deal_id && can('deals.view') && <Button onClick={()=>navigate('/deals/'+detail.deal_id)}>Open deal</Button>}
          </>}
        </DialogContent>
      </Dialog>
      <Dialog open={showCreateDialog} onOpenChange={open=>{if(!saving)setShowCreateDialog(open)}}>
        <DialogContent className="max-w-2xl max-h-[90vh] overflow-auto">
          <DialogHeader><DialogTitle>Record a payment</DialogTitle></DialogHeader>
          {eligible.length===0 ? <p>No outstanding installments are available. A won deal is required.</p> :
          <form onSubmit={handleCreatePayment} className="space-y-4">
            <Label htmlFor="receipt-schedule">Client, deal and installment</Label>
            <select id="receipt-schedule" className="w-full border rounded-md p-2" required value={receipt.payment_schedule_id}
              onChange={event=>setReceipt({...receipt,payment_schedule_id:event.target.value,amount:''})}>
              <option value="">Select an outstanding installment</option>
              {eligible.map(s=><option key={s.id} value={s.payment_schedule_id}>
                {s.client_name}  /  {s.deal_title || s.deal_number}  /  {s.payment_name}  /  {formatCurrency(s.remaining_amount,s.currency)}  /  #{s.id}
              </option>)}
            </select>
            <div className="grid gap-4 sm:grid-cols-2">
              <div><Label htmlFor="receipt-amount">Amount received {installment?.currency}</Label>
                <Input id="receipt-amount" type="number" required min="0.01" step="0.01" max={installment?.remaining_amount} value={receipt.amount}
                  onChange={event=>setReceipt({...receipt,amount:event.target.value})}/></div>
              <div><Label htmlFor="receipt-date">Date received</Label>
                <Input id="receipt-date" type="date" required max={cairoDate()} value={receipt.paid_date}
                  onChange={event=>setReceipt({...receipt,paid_date:event.target.value})}/></div>
              <div><Label htmlFor="receipt-method">Payment method</Label>
                <select id="receipt-method" className="w-full border rounded-md p-2" required value={receipt.method} onChange={event=>setReceipt({...receipt,method:event.target.value})}>
                  <option value="">Select method</option><option value="bank_transfer">Bank Transfer</option>
                  <option value="card">Card</option><option value="cheque">Cheque</option><option value="cash">Cash</option>
                </select></div>
              <div><Label htmlFor="receipt-invoice">Invoice number</Label><Input id="receipt-invoice" value={receipt.invoice_number} onChange={event=>setReceipt({...receipt,invoice_number:event.target.value})}/></div>
            </div>
            <Label htmlFor="receipt-description">Description</Label>
            <Input id="receipt-description" value={receipt.description} onChange={event=>setReceipt({...receipt,description:event.target.value})}/>
            <Label htmlFor="receipt-notes">Internal notes</Label>
            <Textarea id="receipt-notes" value={receipt.notes} onChange={event=>setReceipt({...receipt,notes:event.target.value})}/>
            <Label htmlFor="receipt-tags">Tags (comma separated)</Label>
            <Input id="receipt-tags" value={receipt.tags} onChange={event=>setReceipt({...receipt,tags:event.target.value})}/>
            <DialogFooter>
              <Button type="button" variant="outline" disabled={saving} onClick={()=>setShowCreateDialog(false)}>Cancel</Button>
              <Button type="submit" disabled={!installment||saving}>{saving?'Saving...':'Record payment'}</Button>
            </DialogFooter>
          </form>}
        </DialogContent>
      </Dialog>
    </div>
  );
};

export default Payments;
