import {copyLink} from '@/lib/recordActions';
import {exportCsv} from '@/crm/api';
import {useAuth} from '@/contexts/AuthContext';
import {EditBoothDialog} from '@/components/forms/EditBoothDialog';
import type {Booth} from '@/services/supabaseService';
import {linkedBoothDeal,exhibitionProjection,moneyLabel,totalsLabel,metricLabel,recordedMetric,type MoneyGroups} from '@/lib/commercialViews';
import {all as apiAll,save as apiSave,remove as apiRemove,metadata as apiMetadata} from '@/services/laravelClient';
import {api} from '@/crm/api';
import React, { useState, useEffect, useRef } from 'react';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Progress } from '@/components/ui/progress';
import { useParams, useNavigate } from 'react-router-dom';
import { useToast } from '@/hooks/use-toast';
import {
  ArrowLeft,
  Building2,
  Users,
  DollarSign,
  Calendar,
  MapPin,
  Phone,
  Mail,
  Globe,
  Star,
  Award,
  Target,
  TrendingUp,
  BarChart3,
  PieChart,
  Activity,
  Clock,
  CheckCircle,
  AlertCircle,
  Edit,
  Share2,
  Download,
  Plus,
  Eye,
  FileText,
  CreditCard,
  Handshake,
  Crown,
  Zap,
  Flag,
  Bookmark,
  Heart,
  MessageSquare,
  Settings,
  Ruler,
  Wifi,
  Car,
  Grid3X3,
  XCircle,
  Loader2
} from 'lucide-react';

// Booth data interface
interface BoothData {
  original: Booth;
  currency?:string;
  id: string;
  code: string;
  size_sqm: number;
  price_per_meter: number;
  total_price: number;
  zone: string;
  aisle: string;
  hall: string;
  is_corner: boolean;
  status: 'Available' | 'Reserved' | 'Confirmed' | 'Occupied';
  client?: {
    id: string;
    name: string;
    contact_person: string;
    email: string;
    phone: string;
  };
  expo?: {
    id: string;
    name: string;
    start_date: string;
    end_date: string;
  };
  deal?: {
    currency?:string;
    id: string;
    title: string;
    value: number;
    status: string;
  };
  features: string[];
  reserved_date?: string;
  confirmed_date?: string;
  setup_date?: string;
  breakdown_date?: string;
  notes?: string;
  analytics: BoothAnalytics;
  timeline: BoothEvent[];
}

interface BoothAnalytics {
  revenue_generated: number;
  visitor_count: number;
  lead_conversions: number;
  satisfaction_score: number;
  utilization_rate: number;
  setup_efficiency: number;
}

interface BoothEvent {
  id: string;
  type: 'reservation' | 'confirmation' | 'setup' | 'event' | 'breakdown';
  title: string;
  description: string;
  date: string;
  user: string;
  status: 'completed' | 'pending' | 'cancelled';
}

const BoothDetail = () => {
  const { boothId } = useParams();
  const {can}=useAuth();
  const [editing,setEditing]=useState(false);
  const navigate = useNavigate();
  const { toast } = useToast();
  const loadVersion=useRef(0);
  const [loading, setLoading] = useState(true);
  const [boothData, setBoothData] = useState<BoothData | null>(null);
  const [activeTab, setActiveTab] = useState('overview');

  useEffect(() => {
    loadBoothData();
    return ()=>{loadVersion.current++;};
  }, [boothId]);

  const loadBoothData = async()=>{const version=++loadVersion.current;setLoading(true);setBoothData(null);try{const meta=await apiMetadata();const read=(name:string)=>meta.resources[name]?apiAll(name):Promise.resolve([]);const [booths,deals,expos,clients]=await Promise.all(['booths','deals','exhibitions','clients'].map(read));if(version!==loadVersion.current)return;const b=booths.find(b=>b.id===boothId);if(!b)throw new Error('Booth not found');const deal=linkedBoothDeal(b,deals),client=clients.find(c=>c.id===deal?.client_id),expo=expos.find(e=>e.id===b.exhibition_id);setBoothData({...b,original:b,code:b.booth_code,price_per_meter:b.size_sqm&&b.total_price!=null?b.total_price/b.size_sqm:null,is_corner:!!b.is_corner,status:b.status==='Sold'?'Confirmed':b.status,client:client?{...client,name:client.name}:undefined,expo,deal:deal?{...deal,value:deal.deal_value}:undefined,features:b.features||[],analytics:{revenue_generated:deal?.stage==='closed_won'?deal.deal_value:null,visitor_count:recordedMetric(b.visitor_count),lead_conversions:recordedMetric(b.lead_conversions),satisfaction_score:recordedMetric(b.satisfaction_score),utilization_rate:recordedMetric(b.utilization_rate),setup_efficiency:recordedMetric(b.setup_efficiency)},timeline:[...(b.created_at?[{id:'created',title:'Booth created',date:b.created_at,user:b.created_by_label||'Organizer',type:'event',status:'completed',description:b.name}]:[]),...(deal?[{id:'deal',title:deal.title,date:deal.created_at,user:deal.created_by_name||'Organizer',type:'reservation',status:deal.status,description:deal.client_name}]:[])]} as any);}catch(error){if(version===loadVersion.current)toast({title:'Booth unavailable',description:(error as Error).message,variant:'destructive'});}finally{if(version===loadVersion.current)setLoading(false);}};

  const formatCurrency = (amount:unknown) => moneyLabel(amount,boothData?.currency);

  const getStatusBadge = (status: string) => {
    switch (status) {
      case 'Available':
        return <Badge className="bg-green-100 text-green-800">Available</Badge>;
      case 'Reserved':
        return <Badge className="bg-yellow-100 text-yellow-800">Reserved</Badge>;
      case 'Confirmed':
        return <Badge className="bg-blue-100 text-blue-800">Confirmed</Badge>;
      case 'Occupied':
        return <Badge className="bg-purple-100 text-purple-800">Occupied</Badge>;
      default:
        return <Badge className="bg-gray-100 text-gray-800">{status}</Badge>;
    }
  };

  const getEventIcon = (type: string) => {
    switch (type) {
      case 'reservation': return <Calendar className="h-4 w-4" />;
      case 'confirmation': return <CheckCircle className="h-4 w-4" />;
      case 'setup': return <Settings className="h-4 w-4" />;
      case 'event': return <Activity className="h-4 w-4" />;
      case 'breakdown': return <XCircle className="h-4 w-4" />;
      default: return <Clock className="h-4 w-4" />;
    }
  };

  if (loading) {
    return (
      <div className="flex items-center justify-center min-h-screen">
        <div className="text-center">
          <Loader2 className="h-8 w-8 animate-spin mx-auto mb-4" />
        </div>
      </div>
    );
  }

  if (!boothData) {
    return (
      <div className="flex items-center justify-center min-h-screen">
        <Card className="w-full max-w-md">
          <CardContent className="p-6 text-center">
            <Building2 className="h-12 w-12 text-gray-400 mx-auto mb-4" />
            <h3 className="text-lg font-medium text-gray-900 mb-2">
              Booth Not Found
            </h3>
            <p className="text-gray-600 mb-4">
              The requested booth could not be found.
            </p>
            <Button onClick={() => navigate('/booths')}>
              <ArrowLeft className="h-4 w-4 mr-2" />
              Back to Booths
            </Button>
          </CardContent>
        </Card>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div className="space-y-6">
        <EditBoothDialog isOpen={editing} booth={boothData.original} onClose={()=>setEditing(false)} onSuccess={()=>{setEditing(false);void loadBoothData();}}/>
        {/* Custom header for booth detail */}
        <div className="bg-white border-b">
          <div className="px-6 py-4">
            <div className="flex items-center justify-between">
              <Button
                variant="ghost"
                onClick={() => navigate('/booths')}
                className="flex items-center"
              >
                <ArrowLeft className="h-4 w-4 mr-2" />
                Back
              </Button>

              <div className="flex items-center space-x-4">
                <div className="p-2 bg-blue-100 rounded-lg">
                  <Building2 className="h-6 w-6 text-blue-600" />
                </div>

                <div className="text-left">
                  <div className="flex items-center space-x-3">
                    <h1 className="text-2xl font-bold text-gray-900">
                      Booth {boothData.code}
                    </h1>
                    <div className="flex items-center space-x-2">
                      <Badge variant="outline">{boothData.zone}</Badge>
                      {getStatusBadge(boothData.status)}
                      {boothData.is_corner && <Badge variant="outline">Corner</Badge>}
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <div className="flex items-center justify-end mt-4">
              <div className="flex items-center space-x-3">
                <Button variant="outline" size="sm" onClick={()=>void copyLink(window.location.href)}>
                  <Share2 className="h-4 w-4 mr-2" />
                  Share
                </Button>
                <Button variant="outline" size="sm" disabled={!can('booths.export')} onClick={()=>void exportCsv('booths',[boothData.original],['booth_code','expo_name','hall','zone','size_sqm','total_price','currency','status'])}>
                  <Download className="h-4 w-4 mr-2" />
                  Export
                </Button>
                <Button size="sm" disabled={!can('booths.edit')} onClick={()=>setEditing(true)}>
                  <Edit className="h-4 w-4 mr-2" />
                  Edit Booth
                </Button>
              </div>
            </div>
          </div>
        </div>

        {/* Full-width content area */}
        <div className="px-6">
          <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
            {/* Booth Overview */}
            <div className="lg:col-span-2 space-y-6">
              {/* Main Info */}
              <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <Card>
                  <CardHeader>
                    <CardTitle className="flex items-center">
                      <Building2 className="h-5 w-5 mr-2" />
                      Booth Information
                    </CardTitle>
                  </CardHeader>
                  <CardContent>
                    <div className="space-y-4">
                      <div className="flex justify-between">
                        <span className="text-gray-600">Size</span>
                        <span className="font-medium">{boothData.size_sqm} sqm</span>
                      </div>
                      <div className="border-t pt-2" />
                      <div className="flex justify-between">
                        <span className="text-gray-600">Hall</span>
                        <span className="font-medium">{boothData.hall}</span>
                      </div>
                      <div className="border-t pt-2" />
                      <div className="flex justify-between">
                        <span className="text-gray-600">Aisle</span>
                        <span className="font-medium">{boothData.aisle}</span>
                      </div>
                      <div className="border-t pt-2" />
                      <div className="flex justify-between">
                        <span className="text-gray-600">Price/sqm</span>
                        <span className="font-medium">{formatCurrency(boothData.price_per_meter)}</span>
                      </div>
                      <div className="border-t pt-2" />
                      <div className="flex justify-between">
                        <span className="text-gray-600">Total Price</span>
                        <span className="font-medium">{formatCurrency(boothData.total_price)}</span>
                      </div>
                      <div className="border-t pt-2" />
                      <div className="flex justify-between">
                        <span className="text-gray-600">Type</span>
                        <span className="font-medium">{boothData.is_corner ? 'Corner' : boothData.original.booth_type}</span>
                      </div>
                    </div>

                    <div className="mt-6">
                      <h4 className="font-medium mb-3">
                        Features & Amenities
                      </h4>
                      <div className="flex flex-wrap gap-2">
                        {boothData.features.map((feature, index) => (
                          <Badge key={index} variant="outline" className="text-xs">
                            <Zap className="h-3 w-3 mr-1" />
                            {feature}
                          </Badge>
                        ))}
                      </div>
                    </div>

                    {boothData.notes && (
                      <div className="mt-6">
                        <h4 className="font-medium mb-2">
                          Notes
                        </h4>
                        <p className="text-gray-600 text-sm">{boothData.notes}</p>
                      </div>
                    )}
                  </CardContent>
                </Card>

                {/* Client Information */}
                {boothData.client && (
                  <Card>
                    <CardHeader>
                      <CardTitle className="flex items-center">
                        <Users className="h-5 w-5 mr-2" />
                        Client Information
                      </CardTitle>
                    </CardHeader>
                    <CardContent>
                      <div className="space-y-4">
                        <div className="flex justify-between">
                          <span className="text-gray-600">Company</span>
                          <span className="font-medium">{boothData.client.name}</span>
                        </div>
                        <div className="border-t pt-2" />
                        <div className="flex justify-between">
                          <span className="text-gray-600">Contact Person</span>
                          <span className="font-medium">{boothData.client.contact_person}</span>
                        </div>
                        <div className="border-t pt-2" />
                        <div className="flex justify-between">
                          <span className="text-gray-600">Email</span>
                          <span className="font-medium">{boothData.client.email}</span>
                        </div>
                        <div className="border-t pt-2" />
                        <div className="flex justify-between">
                          <span className="text-gray-600">Phone</span>
                          <span className="font-medium">{boothData.client.phone}</span>
                        </div>
                      </div>
                    </CardContent>
                  </Card>
                )}
              </div>

              {/* Sidebar Info */}
              <div className="space-y-6">
                {/* Status & Dates */}
                <Card>
                  <CardHeader>
                    <CardTitle className="flex items-center">
                      <Clock className="h-5 w-5 mr-2" />
                      Status & Timeline
                    </CardTitle>
                  </CardHeader>
                  <CardContent>
                    <div className="space-y-4">
                      <div className="flex justify-between items-center">
                        <span className="text-gray-600">Current Status</span>
                        {getStatusBadge(boothData.status)}
                      </div>
                      <div className="border-t pt-2" />
                      {boothData.reserved_date && (
                        <div className="flex justify-between">
                          <span className="text-gray-600">Reserved Date</span>
                          <span className="font-medium">{new Date(boothData.reserved_date).toLocaleDateString()}</span>
                        </div>
                      )}
                      {boothData.confirmed_date && (
                        <div className="flex justify-between">
                          <span className="text-gray-600">Confirmed Date</span>
                          <span className="font-medium">{new Date(boothData.confirmed_date).toLocaleDateString()}</span>
                        </div>
                      )}
                      {boothData.expo && (
                        <div className="space-y-2">
                          <div className="flex justify-between">
                            <span className="text-gray-600">Exhibition</span>
                            <span className="font-medium">{boothData.expo.name}</span>
                          </div>
                          <div className="text-sm text-gray-500 text-right">
                            {new Date(boothData.expo.start_date).toLocaleDateString()} - {new Date(boothData.expo.end_date).toLocaleDateString()}
                          </div>
                        </div>
                      )}
                    </div>
                  </CardContent>
                </Card>

                {/* Analytics */}
                <Card>
                  <CardHeader>
                    <CardTitle className="flex items-center">
                      <BarChart3 className="h-5 w-5 mr-2" />
                      Performance Metrics
                    </CardTitle>
                  </CardHeader>
                  <CardContent>
                    <div className="space-y-4">
                      <div className="flex justify-between">
                        <span className="text-gray-600">Revenue:</span>
                        <span className="font-semibold text-green-600">
                          {moneyLabel(boothData.analytics.revenue_generated,boothData.deal?.currency||boothData.currency)}
                        </span>
                      </div>
                      <div className="border-t pt-2" />
                      <div className="flex justify-between">
                        <span className="text-gray-600">Visitors:</span>
                        <span className="font-semibold">
                          {metricLabel(boothData.analytics.visitor_count)}
                        </span>
                      </div>
                      <div className="border-t pt-2" />
                      <div className="flex justify-between">
                        <span className="text-gray-600">Lead Conversions:</span>
                        <span className="font-semibold">
                          {metricLabel(boothData.analytics.lead_conversions)}
                        </span>
                      </div>
                      <div className="border-t pt-2" />
                      <div className="flex justify-between">
                        <span className="text-gray-600">Satisfaction:</span>
                        <span className="font-semibold">
                          {metricLabel(boothData.analytics.satisfaction_score,"/5.0")}
                        </span>
                      </div>
                      <div className="border-t pt-2" />
                      <div className="flex justify-between">
                        <span className="text-gray-600">Utilization:</span>
                        <span className="font-semibold">
                          {metricLabel(boothData.analytics.utilization_rate,"%")}
                        </span>
                      </div>
                    </div>
                  </CardContent>
                </Card>
              </div>
            </div>

            {/* Detailed Tabs */}
            <div className="lg:col-span-1">
              <Tabs value={activeTab} onValueChange={setActiveTab}>
                <TabsList className="grid w-full grid-cols-2">
                  <TabsTrigger value="overview">Overview</TabsTrigger>
                  <TabsTrigger value="timeline">Timeline</TabsTrigger>
                </TabsList>

                <TabsContent value="overview" className="space-y-4">
                  <Card>
                    <CardHeader>
                      <CardTitle>
                        Booth Specifications
                      </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-3">
                      <div className="flex justify-between text-sm">
                        <span className="text-gray-600">Code:</span>
                        <span className="font-medium">{boothData.code}</span>
                      </div>
                      <div className="flex justify-between text-sm">
                        <span className="text-gray-600">Size:</span>
                        <span className="font-medium">{boothData.size_sqm} sqm</span>
                      </div>
                      <div className="flex justify-between text-sm">
                        <span className="text-gray-600">Zone:</span>
                        <span className="font-medium">{boothData.zone}</span>
                      </div>
                      <div className="flex justify-between text-sm">
                        <span className="text-gray-600">Hall:</span>
                        <span className="font-medium">{boothData.hall}</span>
                      </div>
                      <div className="flex justify-between text-sm">
                        <span className="text-gray-600">Aisle:</span>
                        <span className="font-medium">{boothData.aisle}</span>
                      </div>
                    </CardContent>
                  </Card>

                  <Card>
                    <CardHeader>
                      <CardTitle>
                        Quick Actions
                      </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-2">
                      <Button variant="outline" className="w-full justify-start" disabled={!can('booths.edit')} onClick={()=>setEditing(true)}>
                        <Edit className="h-4 w-4 mr-2" />
                        Edit Booth Details
                      </Button>
                      <Button variant="outline" className="w-full justify-start" disabled={boothData.deal?!can('deals.view'):!can('deals.create')||boothData.status!=='Available'} onClick={()=>navigate(boothData.deal?'/deals/'+boothData.deal.id:'/deals?create=1&exhibition='+boothData.original.exhibition_id+'&booth='+boothData.id)}>
                        <Users className="h-4 w-4 mr-2" />
                        {boothData.deal?'View linked deal':'Assign through a deal'}
                      </Button>
                      <Button variant="outline" className="w-full justify-start" disabled={!can('tasks.create')} onClick={()=>navigate('/tasks?create=1&exhibition='+boothData.original.exhibition_id+'&setup='+encodeURIComponent(boothData.code)+(boothData.deal?'&deal='+boothData.deal.id:''))}>
                        <Calendar className="h-4 w-4 mr-2" />
                        Schedule Setup
                      </Button>
                      <Button variant="outline" className="w-full justify-start" disabled={!boothData.deal||!can('documents.create')} onClick={()=>navigate('/contracts?create=1&deal='+boothData.deal.id)}>
                        <FileText className="h-4 w-4 mr-2" />
                        Create linked contract
                      </Button>
                    </CardContent>
                  </Card>
                </TabsContent>

                <TabsContent value="timeline" className="space-y-4">
                  <Card>
                    <CardHeader>
                      <CardTitle>
                        Activity Timeline
                      </CardTitle>
                    </CardHeader>
                    <CardContent>
                      <div className="space-y-4">
                        {boothData.timeline.map((event) => (
                          <div key={event.id} className="flex items-start space-x-3">
                            <div className="flex-shrink-0 mt-1">
                              {getEventIcon(event.type)}
                            </div>
                            <div className="flex-1 min-w-0">
                              <div className="flex items-center justify-between">
                                <p className="text-sm font-medium text-gray-900">{event.title}</p>
                                <p className="text-xs text-gray-500">
                                  {new Date(event.date).toLocaleDateString()}
                                </p>
                              </div>
                              <p className="text-sm text-gray-600">{event.description}</p>
                              <div className="flex items-center justify-between mt-1">
                                <span className="text-xs text-gray-500">by {event.user}</span>
                                <Badge variant="outline" className="text-xs">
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
              </Tabs>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
};

export default BoothDetail;
