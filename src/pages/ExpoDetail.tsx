import {copyLink,openWebLink} from '@/lib/recordActions';
import {exportCsv} from '@/crm/api';
import {linkedBoothDeal,exhibitionProjection,moneyLabel,totalsLabel,metricLabel,recordedMetric,type MoneyGroups} from '@/lib/commercialViews';
import {all as apiAll,save as apiSave,remove as apiRemove,metadata as apiMetadata} from '@/services/laravelClient';
import {api} from '@/crm/api';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import ExhibitorReadiness from '@/b2b/ExhibitorReadiness';
import {useAuth} from '@/contexts/AuthContext';
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Progress } from "@/components/ui/progress";
import { useState, useEffect, useRef } from "react";
import { useParams, useNavigate, useSearchParams } from "react-router-dom";
import { useToast } from "@/hooks/use-toast";
import {
  ArrowLeft,
  Globe,
  Users,
  DollarSign,
  Calendar,
  MapPin,
  Building2,
  Trophy,
  CheckCircle,
  Clock,
  AlertTriangle,
  Eye,
  Edit,
  Share2,
  Download,
  Plus,
  FileText,
  BarChart3,
  PieChart,
  Activity,
  TrendingUp,
  Star,
  Award,
  Target,
  Play,
  XCircle,
  Pause,
  Zap,
  ExternalLink,
  User,
  Briefcase,
  Mail,
  Phone,
  Loader2
} from "lucide-react";

interface ExpoData {
  confirmedExhibitors: {id:string;name:string}[];
  id: string;
  expo_number: string;
  name: string;
  description: string;
  theme?: string;
  start_date: string;
  end_date: string;
  city?: string;
  country?: string;
  venue_name?: string;
  status: 'Planning' | 'Marketing' | 'Registration Open' | 'Active' | 'Completed' | 'Cancelled' | 'Postponed';
  priority: string;
  expected_visitors?: number;
  booth_count?: number;
  budget?: number;
  manager_name?: string;
  organizer_name?: string;
  website_url?: string;
  tags?: string[];
  totalBooths: number;
  bookedBooths: number;
  totalRevenue: MoneyGroups;
  occupancyRate: number;
  sponsors: number;
  attendees: number;
  analytics: ExpoAnalytics;
  timeline: ExpoEvent[];
}

interface ExpoAnalytics {
  total_exhibitors: number;
  total_visitors: number;
  revenue_generated: MoneyGroups;
  satisfaction_score: number;
  lead_conversions: number;
  networking_sessions: number;
}

interface ExpoEvent {
  id: string;
  type: 'planning' | 'setup' | 'opening' | 'event' | 'closing' | 'marketing';
  title: string;
  description: string;
  date: string;
  user: string;
  status: 'completed' | 'pending' | 'cancelled';
}

const ExpoDetail = () => {
  const {can} = useAuth();
  const { expoId } = useParams();
  const navigate = useNavigate();
  const { toast } = useToast();
  const loadVersion=useRef(0);
  const [loading, setLoading] = useState(true);
  const [expoData, setExpoData] = useState<ExpoData | null>(null);
  const [searchParams, setSearchParams] = useSearchParams();
  const requestedTab = searchParams.get('tab') || 'overview';
  const activeTab = ['overview','exhibitors','timeline','analytics',...(can('b2b.readiness.view')?['readiness']:[])].includes(requestedTab) ? requestedTab : 'overview';
  const setActiveTab = (value:string) => setSearchParams(previous => {const next=new URLSearchParams(previous);next.set('tab',value);return next;},{replace:true});
  useEffect(() => {
    if (loading || activeTab === 'overview') return;
    const frame = requestAnimationFrame(() => document.getElementById('expo-detail-tabs')?.scrollIntoView({block:'start'}));
    return () => cancelAnimationFrame(frame);
  }, [activeTab, loading]);

  useEffect(() => {
    loadExpoData();
    return ()=>{loadVersion.current++;};
  }, [expoId]);

  const loadExpoData = async()=>{const version=++loadVersion.current;setLoading(true);setExpoData(null);try{const meta=await apiMetadata();const read=(name:string)=>meta.resources[name]?apiAll(name):Promise.resolve([]);const [expos,booths,deals]=await Promise.all(['exhibitions','booths','deals'].map(read));if(version!==loadVersion.current)return;const e=expos.find(e=>e.id===expoId);if(!e)throw new Error('Exhibition not found');const projection=exhibitionProjection(e,booths,deals);if(!meta.resources.deals){projection.totalRevenue=null;projection.sponsors=null as any;projection.exhibitors=null as any;}if(!meta.resources.booths){projection.totalBooths=null as any;projection.bookedBooths=null as any;projection.occupancyRate=null as any;}const confirmedExhibitors=Array.from(new Map(deals.filter(d=>d.exhibition_id===expoId&&d.stage==='closed_won'&&d.deal_type==='booth'&&d.client_id).map(d=>[d.client_id,{id:d.client_id,name:d.client_name||'Company name unavailable'}])).values());
    if(!can('financial.fields.view')) projection.totalRevenue=null;
    setExpoData({...e,...projection,confirmedExhibitors,attendees:recordedMetric(e.expected_visitors),tags:e.tags||[],analytics:{total_exhibitors:projection.exhibitors,total_visitors:recordedMetric(e.visitor_metrics?.registered),revenue_generated:projection.totalRevenue,satisfaction_score:recordedMetric(e.satisfaction_score),lead_conversions:recordedMetric(e.lead_conversions),networking_sessions:recordedMetric(e.networking_sessions)},timeline:[{id:'start',type:'opening',title:'Exhibition start',description:e.venue_name,date:e.start_date,user:e.manager_name||'Organizer',status:'scheduled'},{id:'end',type:'closing',title:'Exhibition end',description:e.venue_name,date:e.end_date,user:e.manager_name||'Organizer',status:'scheduled'}]} as any);}catch(error){if(version===loadVersion.current)toast({title:'Exhibition unavailable',description:(error as Error).message,variant:'destructive'});}finally{if(version===loadVersion.current)setLoading(false);}};

  const formatCurrency = (amount:MoneyGroups) => totalsLabel(amount);

  const formatDate = (dateString: string) => {
    return new Date(dateString).toLocaleDateString('en-US', {
      year: 'numeric',
      month: 'long',
      day: 'numeric'
    });
  };

  const formatDateTime = (dateString: string) => {
    return new Date(dateString).toLocaleString('en-US', {
      year: 'numeric',
      month: 'short',
      day: 'numeric',
      hour: '2-digit',
      minute: '2-digit'
    });
  };

  const getStatusBadge = (status: string) => {
    const statusConfig = {
      'Planning': { color: 'bg-blue-100 text-blue-800 border-blue-200', icon: <Clock className="h-3 w-3 mr-1" /> },
      'Marketing': { color: 'bg-orange-100 text-orange-800 border-orange-200', icon: <Target className="h-3 w-3 mr-1" /> },
      'Registration Open': { color: 'bg-purple-100 text-purple-800 border-purple-200', icon: <Users className="h-3 w-3 mr-1" /> },
      'Active': { color: 'bg-green-100 text-green-800 border-green-200', icon: <Play className="h-3 w-3 mr-1" /> },
      'Completed': { color: 'bg-gray-100 text-gray-800 border-gray-200', icon: <CheckCircle className="h-3 w-3 mr-1" /> },
      'Cancelled': { color: 'bg-red-100 text-red-800 border-red-200', icon: <XCircle className="h-3 w-3 mr-1" /> },
      'Postponed': { color: 'bg-yellow-100 text-yellow-800 border-yellow-200', icon: <Pause className="h-3 w-3 mr-1" /> }
    };

    const config = statusConfig[status as keyof typeof statusConfig] || statusConfig['Planning'];

    return (
      <Badge className={`${config.color}`}>
        {config.icon}
        {status}
      </Badge>
    );
  };

  const getEventIcon = (type: string) => {
    switch (type) {
      case 'planning': return <FileText className="h-4 w-4" />;
      case 'setup': return <Building2 className="h-4 w-4" />;
      case 'opening': return <Play className="h-4 w-4" />;
      case 'event': return <Calendar className="h-4 w-4" />;
      case 'closing': return <Award className="h-4 w-4" />;
      case 'marketing': return <Target className="h-4 w-4" />;
      default: return <Activity className="h-4 w-4" />;
    }
  };

  const getEventStatusColor = (status: string) => {
    switch (status) {
      case 'completed': return 'bg-green-100 text-green-800 border-green-200';
      case 'pending': return 'bg-yellow-100 text-yellow-800 border-yellow-200';
      case 'cancelled': return 'bg-red-100 text-red-800 border-red-200';
      default: return 'bg-gray-100 text-gray-800 border-gray-200';
    }
  };

  if (loading) {
    return (
      <div className="space-y-6">

        <div className="flex items-center justify-between">

          <Button variant="outline" onClick={() => navigate('/expos')}>
            <ArrowLeft className="h-4 w-4 mr-2" />
            Back
          </Button>

        </div>

        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
          {[...Array(3)].map((_, i) => (
            <div key={i} className="h-32 bg-gray-200 animate-pulse rounded-lg" />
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

  if (!expoData) {
    return (
      <div className="space-y-6">

        <Button variant="outline" onClick={() => navigate('/expos')}>
          <ArrowLeft className="h-4 w-4 mr-2" />
          Back
        </Button>

        <Card>
          <CardContent className="p-12 text-center">
            <Building2 className="h-12 w-12 text-muted-foreground mx-auto mb-4" />
            <h3 className="text-lg font-semibold mb-2">
              Exhibition Not Found
            </h3>
            <p className="text-muted-foreground mb-4">
              The requested exhibition could not be found.
            </p>
            <Button onClick={() => navigate('/expos')}>
              <ArrowLeft className="h-4 w-4 mr-2" />
              Back to Exhibitions
            </Button>
          </CardContent>
        </Card>
      </div>
    );
  }

  return (
    <div className="space-y-6">

      {/* Header */}
      <div className="flex items-center justify-between">

        <Button variant="outline" onClick={() => navigate('/expos')}>
          <ArrowLeft className="h-4 w-4 mr-2" />
          Back
        </Button>
        <div className="flex-1 mx-6">

          <div className="flex items-center space-x-4">
            <Building2 className="h-8 w-8 text-blue-600" />
            <div>
              <h1 className="text-3xl font-bold tracking-tight">{expoData.name}</h1>
              <div className="flex items-center space-x-4 mt-2">
                <span className="text-muted-foreground">
                  <MapPin className="inline h-4 w-4 mr-1" />
                  {expoData.venue_name}
                </span>
                {getStatusBadge(expoData.status)}
              </div>
            </div>
          </div>

        </div>

        <div className="flex items-center space-x-3">
          <Button variant="outline" onClick={()=>void copyLink(window.location.href)}>
            <Share2 className="h-4 w-4 mr-2" />
            Share
          </Button>
          <Button variant="outline" disabled={!can('exhibitions.export')} onClick={()=>void exportCsv('exhibitions',[expoData],['expo_number','name','status','venue_name','start_date','end_date','expected_visitors'])}>
            <Download className="h-4 w-4 mr-2" />
            Export
          </Button>
          <Button disabled={!can('exhibitions.edit')} onClick={()=>navigate('/expos?edit='+expoData.id)}>
            <Edit className="h-4 w-4 mr-2" />
            Edit Exhibition
          </Button>
        </div>

      </div>

      {/* Key Metrics Cards */}
      <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-4">
        <Card>
          <CardContent className="p-4">
            <div className="flex items-center space-x-2">
              <DollarSign className="h-4 w-4 text-green-600" />
              <div>
                <p className="text-sm font-medium text-muted-foreground">
                  Total Revenue
                </p>
                <p className="text-2xl font-bold">
                  {formatCurrency(expoData.analytics.revenue_generated)}
                </p>
              </div>
              <TrendingUp className="h-4 w-4 text-green-600 ml-auto" />
            </div>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="p-4">
            <div className="flex items-center space-x-2">
              <Users className="h-4 w-4 text-blue-600" />
              <div>
                <p className="text-sm font-medium text-muted-foreground">
                  Registered Visitors
                </p>
                <p className="text-2xl font-bold">
                  {metricLabel(expoData.analytics.total_visitors)}
                </p>
              </div>
              <Activity className="h-4 w-4 text-blue-600 ml-auto" />
            </div>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="p-4">
            <div className="flex items-center space-x-2">
              <Target className="h-4 w-4 text-purple-600" />
              <div>
                <p className="text-sm font-medium text-muted-foreground">
                  Lead Conversions
                </p>
                <p className="text-2xl font-bold">
                  {metricLabel(expoData.analytics.lead_conversions)}
                </p>
              </div>
              <Zap className="h-4 w-4 text-purple-600 ml-auto" />
            </div>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="p-4">
            <div className="flex items-center space-x-2">
              <Users className="h-4 w-4 text-orange-600" />
              <div>
                <p className="text-sm font-medium text-muted-foreground">
                  Networking Sessions
                </p>
                <p className="text-2xl font-bold">
                  {metricLabel(expoData.analytics.networking_sessions)}
                </p>
              </div>
              <Briefcase className="h-4 w-4 text-orange-600 ml-auto" />
            </div>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="p-4">
            <div className="flex items-center space-x-2">
              <Star className="h-4 w-4 text-yellow-600" />
              <div>
                <p className="text-sm font-medium text-muted-foreground">
                  Satisfaction Score
                </p>
                <p className="text-2xl font-bold">
                  {metricLabel(expoData.analytics.satisfaction_score,"/5.0")}
                </p>
              </div>
              <Award className="h-4 w-4 text-yellow-600 ml-auto" />
            </div>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="p-4">
            <div className="flex items-center space-x-2">
              <Trophy className="h-4 w-4 text-green-600" />
              <div>
                <p className="text-sm font-medium text-muted-foreground">
                  Sponsors
                </p>
                <p className="text-2xl font-bold">
                  {expoData.sponsors??'Not available'}
                </p>
              </div>
              <Building2 className="h-4 w-4 text-green-600 ml-auto" />
            </div>
          </CardContent>
        </Card>
      </div>

      {/* Main Content */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">

        {/* Left Column - Main Info */}
        <div className="lg:col-span-2 space-y-6">

          {/* Exhibition Information */}
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center">
                <Building2 className="h-5 w-5 mr-2" />
                Exhibition Information
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">

              <div>
                <h4 className="font-medium mb-2">Description</h4>
                <p className="text-muted-foreground">{expoData.description}</p>
              </div>

              <div className="grid grid-cols-1 md:grid-cols-2 gap-4">

                <div>
                  <span className="font-medium">Start Date</span>
                  <p className="text-muted-foreground">{formatDate(expoData.start_date)}</p>
                </div>

                <div>
                  <span className="font-medium">End Date</span>
                  <p className="text-muted-foreground">{formatDate(expoData.end_date)}</p>
                </div>

                <div>
                  <span className="font-medium">Duration</span>
                  <p className="text-muted-foreground">
                    {1+Math.round((new Date(expoData.end_date).getTime() - new Date(expoData.start_date).getTime()) / 86400000)} day(s)
                  </p>
                </div>

                <div>
                  <span className="font-medium">Venue</span>
                  <p className="text-muted-foreground">{expoData.venue_name}</p>
                </div>

                <div>
                  <span className="font-medium">Total Booths</span>
                  <p className="text-muted-foreground">{expoData.totalBooths??'Not available'}</p>
                </div>

                <div>
                  <span className="font-medium">Occupancy</span>
                  <p className="text-muted-foreground">{expoData.occupancyRate==null?'Not available':expoData.occupancyRate.toFixed(1)+'%'}</p>
                </div>

              </div>

              {/* Tags */}
              {expoData.tags && expoData.tags.length > 0 && (
                <div>
                  <span className="font-medium">Tags</span>
                  <div className="flex flex-wrap gap-2 mt-2">
                    {expoData.tags.map((tag, index) => (
                      <Badge key={index} variant="secondary">
                        {tag}
                      </Badge>
                    ))}
                  </div>
                </div>
              )}
            </CardContent>
          </Card>

          {/* Performance Analytics */}
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center">
                <BarChart3 className="h-5 w-5 mr-2" />
                Performance Analytics
              </CardTitle>
            </CardHeader>
            <CardContent>
              <div className="grid grid-cols-2 md:grid-cols-3 gap-4">

                <div className="text-center">
                  <p className="text-2xl font-bold">{metricLabel(expoData.analytics.total_exhibitors)}</p>
                  <p className="text-sm text-muted-foreground">Exhibitors</p>
                </div>

                <div className="text-center">
                  <p className="text-2xl font-bold">{metricLabel(expoData.analytics.total_visitors)}</p>
                  <p className="text-sm text-muted-foreground">Visitors</p>
                </div>

                <div className="text-center">
                  <p className="text-2xl font-bold">{metricLabel(expoData.analytics.lead_conversions)}</p>
                  <p className="text-sm text-muted-foreground">Lead Conversions</p>
                </div>

                <div className="text-center">
                  <p className="text-2xl font-bold">{metricLabel(expoData.analytics.networking_sessions)}</p>
                  <p className="text-sm text-muted-foreground">Networking Sessions</p>
                </div>

                <div className="text-center">
                  <p className="text-2xl font-bold">{metricLabel(expoData.analytics.satisfaction_score,"/5.0")}</p>
                  <p className="text-sm text-muted-foreground">Satisfaction Score</p>
                </div>

                <div className="text-center">
                  <p className="text-2xl font-bold">{expoData.sponsors??'Not available'}</p>
                  <p className="text-sm text-muted-foreground">Sponsors</p>
                </div>

              </div>
            </CardContent>
          </Card>
        </div>

        {/* Right Column - Sidebar Info */}
        <div className="space-y-6">

          {/* Revenue & Stats */}
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center">
                <DollarSign className="h-5 w-5 mr-2" />
                Revenue & Statistics
              </CardTitle>
            </CardHeader>
            <CardContent>
              <div className="text-center mb-4">
                <p className="text-3xl font-bold text-green-600">{formatCurrency(expoData.totalRevenue)}</p>
                <p className="text-sm text-muted-foreground">Total Revenue</p>
              </div>

              <div className="space-y-3">
                <div className="flex justify-between">
                  <span className="text-sm">Booth Occupancy:</span>
                  <span className="text-sm font-medium">
                    {expoData.bookedBooths??'Not available'} / {expoData.totalBooths??'Not available'}
                  </span>
                </div>
                <Progress value={expoData.occupancyRate??0} className="h-2" />
              </div>

              <div className="space-y-2 mt-4">
                <div className="flex justify-between text-sm">
                  <span>Expected Attendees:</span>
                  <span className="font-medium">{metricLabel(expoData.attendees)}</span>
                </div>
                <div className="flex justify-between text-sm">
                  <span>Sponsors:</span>
                  <span className="font-medium">{expoData.sponsors??'Not available'}</span>
                </div>
                <div className="flex justify-between text-sm">
                  <span>Satisfaction:</span>
                  <span className="font-medium">{metricLabel(expoData.analytics.satisfaction_score,"/5.0")}</span>
                </div>
              </div>
            </CardContent>
          </Card>

          {/* Exhibition Details */}
          <Card>
            <CardHeader>
              <CardTitle>Exhibition Details</CardTitle>
            </CardHeader>
            <CardContent className="space-y-3">
              <div className="flex justify-between text-sm">
                <span>Expo Number:</span>
                <span className="font-medium">{expoData.expo_number}</span>
              </div>
              <div className="flex justify-between text-sm">
                <span>Status:</span>
                {getStatusBadge(expoData.status)}
              </div>
              <div className="flex justify-between text-sm">
                <span>Priority:</span>
                <Badge variant="outline">
                  {expoData.priority}
                </Badge>
              </div>
              {expoData.theme && (
                <div className="flex justify-between text-sm">
                  <span>Theme:</span>
                  <span className="font-medium">{expoData.theme}</span>
                </div>
              )}
              <div className="flex justify-between text-sm">
                <span>Location:</span>
                <span className="font-medium">{expoData.city}, {expoData.country}</span>
              </div>
              {expoData.manager_name && (
                <div className="flex justify-between text-sm">
                  <span>Manager:</span>
                  <span className="font-medium">{expoData.manager_name}</span>
                </div>
              )}
              {expoData.organizer_name && (
                <div className="flex justify-between text-sm">
                  <span>Organizer:</span>
                  <span className="font-medium">{expoData.organizer_name}</span>
                </div>
              )}
              {expoData.website_url && (
                <div className="pt-2">
                  <Button
                    variant="outline"
                    size="sm"
                    className="w-full"
                    onClick={() => openWebLink(expoData.website_url)}
                  >
                    <ExternalLink className="h-4 w-4 mr-2" />
                    Visit Website
                  </Button>
                </div>
              )}
            </CardContent>
          </Card>

          {/* Quick Actions */}
          <Card>
            <CardHeader>
              <CardTitle>Quick Actions</CardTitle>
            </CardHeader>
            <CardContent className="space-y-2">
              <Button variant="outline" className="w-full" disabled={!can('booths.view')} onClick={() => navigate('/booths?exhibition='+expoData.id)}>
                <Building2 className="h-4 w-4 mr-2" />
                Manage Booths
              </Button>
              <Button variant="outline" className="w-full" disabled={!can('deals.view')} onClick={()=>setActiveTab('exhibitors')}>
                <Users className="h-4 w-4 mr-2" />
                View Exhibitors
              </Button>
              <Button variant="outline" className="w-full" disabled={!can('sponsorship_packages.view')} onClick={()=>navigate('/sponsorship?exhibition='+expoData.id)}>
                <Trophy className="h-4 w-4 mr-2" />
                Manage Sponsors
              </Button>
              <Button variant="outline" className="w-full" onClick={()=>setActiveTab('analytics')}>
                <FileText className="h-4 w-4 mr-2" />
                View Report
              </Button>
            </CardContent>
          </Card>
        </div>

      </div>

      {/* Detailed Tabs */}
      <Tabs id="expo-detail-tabs" value={activeTab} onValueChange={setActiveTab} className="space-y-4" style={{scrollMarginTop:'6rem'}}>
        <TabsList>
          <TabsTrigger value="overview">Overview</TabsTrigger>
          <TabsTrigger value="exhibitors">Exhibitors</TabsTrigger>
          {can('b2b.readiness.view') && <TabsTrigger value="readiness">Operational readiness</TabsTrigger>}
          <TabsTrigger value="timeline">Timeline</TabsTrigger>
          <TabsTrigger value="analytics">Analytics</TabsTrigger>
        </TabsList>
        <TabsContent value="overview" className="space-y-4">
          <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
            <Card>
              <CardHeader>
                <CardTitle>Exhibition Details</CardTitle>
              </CardHeader>
              <CardContent className="space-y-3">
                <div className="flex justify-between text-sm">
                  <span>Status:</span>
                  {getStatusBadge(expoData.status)}
                </div>
                <div className="flex justify-between text-sm">
                  <span>Venue:</span>
                  <span className="font-medium">{expoData.venue_name}</span>
                </div>
                <div className="flex justify-between text-sm">
                  <span>Duration:</span>
                  <span className="font-medium">
                    {1+Math.round((new Date(expoData.end_date).getTime() - new Date(expoData.start_date).getTime()) / 86400000)} day(s)
                  </span>
                </div>
                <div className="flex justify-between text-sm">
                  <span>Total Booths:</span>
                  <span className="font-medium">{expoData.totalBooths??'Not available'}</span>
                </div>
                <div className="flex justify-between text-sm">
                  <span>Booked Booths:</span>
                  <span className="font-medium">{expoData.bookedBooths??'Not available'}</span>
                </div>
              </CardContent>
            </Card>
            <Card>
              <CardHeader>
                <CardTitle>Key Metrics</CardTitle>
              </CardHeader>
              <CardContent className="space-y-3">
                <div className="flex justify-between text-sm">
                  <span>Revenue:</span>
                  <span className="font-medium">{formatCurrency(expoData.totalRevenue)}</span>
                </div>
                <div className="flex justify-between text-sm">
                  <span>Occupancy Rate:</span>
                  <span className="font-medium">{expoData.occupancyRate==null?'Not available':expoData.occupancyRate.toFixed(1)+'%'}</span>
                </div>
                <div className="flex justify-between text-sm">
                  <span>Expected Visitors:</span>
                  <span className="font-medium">{metricLabel(expoData.attendees)}</span>
                </div>
                <div className="flex justify-between text-sm">
                  <span>Sponsors:</span>
                  <span className="font-medium">{expoData.sponsors??'Not available'}</span>
                </div>
                <div className="flex justify-between text-sm">
                  <span>Satisfaction:</span>
                  <span className="font-medium">{metricLabel(expoData.analytics.satisfaction_score,"/5.0")}</span>
                </div>
              </CardContent>
            </Card>
          </div>
        </TabsContent>
        <TabsContent value="exhibitors" className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>Exhibitor Management</CardTitle>
            </CardHeader>
            <CardContent>
              <div className="text-center py-8">
                <Users className="h-12 w-12 text-muted-foreground mx-auto mb-4" />
                <h3 className="text-lg font-semibold mb-2">Exhibitor Directory</h3>
                <p className="text-muted-foreground mb-4">
                  {expoData.analytics.total_exhibitors==null?'Exhibitor records unavailable.':expoData.confirmedExhibitors.length?'Confirmed booth clients':'No confirmed booth clients yet.'}
                </p>
                <>{expoData.confirmedExhibitors.map(client=><div key={client.id}><Button variant="link" disabled={!can('clients.view')} onClick={()=>navigate('/clients/'+client.id)}>{client.name}</Button></div>)}</>
                <Button disabled={!can('deals.create')} onClick={()=>navigate('/deals?create=1&exhibition='+expoData.id)}>
                  <Plus className="h-4 w-4 mr-2" />
                  New booth deal
                </Button>
              </div>
            </CardContent>
          </Card>
        </TabsContent>
        {can('b2b.readiness.view') && expoId && <TabsContent value="readiness"><ExhibitorReadiness key={expoId} event={expoId}/></TabsContent>}
        <TabsContent value="timeline" className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>Exhibition Timeline</CardTitle>
            </CardHeader>
            <CardContent>
              <div className="space-y-4">
                {expoData.timeline.map((event) => (
                  <div key={event.id} className="flex items-start space-x-4 p-4 border rounded-lg">
                    <div className="flex-shrink-0 w-8 h-8 bg-blue-100 rounded-full flex items-center justify-center">
                      {getEventIcon(event.type)}
                    </div>
                    <div className="flex-1">
                      <div className="flex items-center justify-between mb-1">
                        <h4 className="font-medium">{event.title}</h4>
                        <span className="text-xs text-muted-foreground">
                          {formatDateTime(event.date)}
                        </span>
                      </div>
                      <p className="text-sm text-muted-foreground mb-2">{event.description}</p>
                      <div className="flex items-center justify-between text-xs">
                        <span className="text-muted-foreground">by {event.user}</span>
                        <Badge className={getEventStatusColor(event.status)}>
                          {event.status}
                        </Badge>
                      </div>
                    </div>
                  </div>
                ))}
              </div>
            </CardContent>
          </Card>
        </TabsContent>
        <TabsContent value="analytics" className="space-y-4">
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            <Card>
              <CardContent className="p-6">
                <div className="flex items-center space-x-2">
                  <DollarSign className="h-4 w-4 text-green-600" />
                  <div>
                    <p className="text-sm font-medium text-muted-foreground">
                      Total Revenue
                    </p>
                    <p className="text-2xl font-bold">
                      {formatCurrency(expoData.analytics.revenue_generated)}
                    </p>
                  </div>
                  <TrendingUp className="h-4 w-4 text-green-600 ml-auto" />
                </div>
              </CardContent>
            </Card>
            <Card>
              <CardContent className="p-6">
                <div className="flex items-center space-x-2">
                  <Users className="h-4 w-4 text-blue-600" />
                  <div>
                    <p className="text-sm font-medium text-muted-foreground">
                      Registered Visitors
                    </p>
                    <p className="text-2xl font-bold">
                      {metricLabel(expoData.analytics.total_visitors)}
                    </p>
                  </div>
                  <Activity className="h-4 w-4 text-blue-600 ml-auto" />
                </div>
              </CardContent>
            </Card>
            <Card>
              <CardContent className="p-6">
                <div className="flex items-center space-x-2">
                  <Target className="h-4 w-4 text-purple-600" />
                  <div>
                    <p className="text-sm font-medium text-muted-foreground">
                      Lead Conversions
                    </p>
                    <p className="text-2xl font-bold">
                      {metricLabel(expoData.analytics.lead_conversions)}
                    </p>
                  </div>
                  <Zap className="h-4 w-4 text-purple-600 ml-auto" />
                </div>
              </CardContent>
            </Card>
            <Card>
              <CardContent className="p-6">
                <div className="flex items-center space-x-2">
                  <Star className="h-4 w-4 text-yellow-600" />
                  <div>
                    <p className="text-sm font-medium text-muted-foreground">
                      Satisfaction Score
                    </p>
                    <p className="text-2xl font-bold">
                      {metricLabel(expoData.analytics.satisfaction_score,"/5.0")}
                    </p>
                  </div>
                  <Award className="h-4 w-4 text-yellow-600 ml-auto" />
                </div>
              </CardContent>
            </Card>
          </div>

          <Card>
            <CardHeader>
              <CardTitle>Booth occupancy</CardTitle>
            </CardHeader>
            <CardContent>
              <div className="h-64 flex items-center justify-center border-2 border-dashed border-gray-300 rounded-lg">
                <div className="text-center">
                  <BarChart3 className="h-8 w-8 text-muted-foreground mx-auto mb-2" />
                  <p className="text-sm text-muted-foreground">
                    {expoData.totalBooths==null?'Booth data unavailable.':expoData.totalBooths===0?'No booths recorded.':<><progress value={expoData.bookedBooths} max={expoData.totalBooths} aria-label="Booked booths"/><br/>{expoData.bookedBooths} of {expoData.totalBooths} booths booked</>}
                  </p>
                </div>
              </div>
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>
    </div>
  );
};

export default ExpoDetail;
