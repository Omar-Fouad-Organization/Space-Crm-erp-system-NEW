import {all as apiAll,save as apiSave,remove as apiRemove,metadata as apiMetadata} from '@/services/laravelClient';
import {api} from '@/crm/api';
import {useSearchParams} from 'react-router-dom';
import {dealPricingPreview,moneyLabel} from '@/lib/commercialViews';
import React, { useState, useEffect } from 'react';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import {
  Loader2,
  Briefcase,
  DollarSign,
  CreditCard,
  Target,
  Building2,
  Calendar,
  Percent,
  Plus,
  X,
  Download,
  User,
  ArrowRight
} from 'lucide-react';
import { useToast } from '@/hooks/use-toast';
import { useCurrency } from '@/contexts/CurrencyContext';
import { useUserTracking } from '@/hooks/useUserTracking';
import { supabase } from '@/integrations/supabase/client';
import { boothService, dealService, expoService } from '@/services/supabaseService';
import type { Client, Exhibition, Booth } from '@/services/supabaseService';

interface CreateDealDialogProps {
  isOpen: boolean;
  onClose: () => void;
  onSuccess: () => void;
  clients: Client[];
  exhibitions: Exhibition[];
}

interface Installment {
  percentage: string;
  amount: string;
  due_date: string;
  description: string;
}

// Booth interface imported from services
interface Sponsorship {
  id: string;
  package_name: string;
  package_tier: string;
  exhibition_id: string;
  currency: string;
  base_price: number;
  benefits: string;
}

const DEAL_TYPES = [
  { value: 'booth', label: 'Booth Deal' },
  { value: 'sponsorship', label: 'Sponsor Deal' },
  { value: 'sector_sponsor', label: 'Sector Sponsor Deal' },
];

const PAYMENT_METHODS = [
  { value: 'bank_transfer', label: 'Bank Transfer' },
  { value: 'credit_card', label: 'Credit Card' },
  { value: 'cash', label: 'Cash' },
  { value: 'check', label: 'Check' }
];

const CreateDealDialog: React.FC<CreateDealDialogProps> = ({
  isOpen,
  onClose,
  onSuccess,
  clients,
  exhibitions
}) => {
  const { toast } = useToast();
  const [query]=useSearchParams();
  const {currency:defaultCurrency}=useCurrency();
  const { userId, userName, userEmail } = useUserTracking();
  const [loading, setLoading] = useState(false);
  const [cashPolicy, setCashPolicy] = useState<boolean|null>(null);
  useEffect(() => {
    if (!isOpen) return;
    let active = true;
    apiMetadata().then(m => { if (active) setCashPolicy(Boolean(m.features?.cash_commissions)); })
      .catch(error => toast({title:'Pricing policy unavailable',description:(error as Error).message,variant:'destructive'}));
    return () => { active = false; };
  }, [isOpen]);
  const [activeTab, setActiveTab] = useState('basic');

  // Booth and Sponsorship data
  const [boothOptions, setBooths] = useState<Booth[]>([]);
  const [sponsorOptions, setSponsorships] = useState<Sponsorship[]>([]);
  const [loadingBooths, setLoadingBooths] = useState(false);
  const [loadingSponsorships, setLoadingSponsorships] = useState(false);

  const [formData, setFormData] = useState({
    title: '',
    description: '',
    client_id: '',
    exhibition_id: '',
    deal_type: '',
    package_id: '',
    base_price: '',
    discount_percentage: '',
    discount_amount: '',
    tax_percentage: '14',
    tax_amount: '',
    commission_percentage: '5',
    commission_amount: '',
    total_amount: '',
    payment_plan_type: 'full_payment',
    payment_method: 'bank_transfer',
    installments: [
      { percentage: '30', amount: '', due_date: '', description: 'Initial Payment' },
      { percentage: '40', amount: '', due_date: '', description: 'Second Payment' },
      { percentage: '30', amount: '', due_date: '', description: 'Final Payment' }
    ] as Installment[],
    notes: '',
    terms_conditions: '',
    special_requirements: ''
  });

  const booths=boothOptions.filter(b=>!formData.exhibition_id||b.exhibition_id===formData.exhibition_id);
  const sponsorships=sponsorOptions.filter(p=>!formData.exhibition_id||p.exhibition_id===formData.exhibition_id);
  const selectedPackage=formData.deal_type==='booth'?booths.find(b=>b.id===formData.package_id):sponsorships.find(p=>p.id===formData.package_id);
  const formatAmount=(value:number)=>moneyLabel(value,selectedPackage?.currency||defaultCurrency);

  // Auto-calculate financial values
  useEffect(() => {
    if (cashPolicy === null) return;
    const preview = dealPricingPreview(formData.base_price, formData.discount_percentage, formData.tax_percentage, formData.commission_percentage, cashPolicy);
    if (!preview) return;
    const totalAmount = Number(preview.total_amount);

    setFormData(prev => ({
      ...prev,
      ...preview
    }));

    // Update installment amounts
    if (formData.payment_plan_type === 'installments') {
      const updatedInstallments = formData.installments.map(installment => ({
        ...installment,
        amount: ((totalAmount * parseFloat(installment.percentage)) / 100).toFixed(2)
      }));

      setFormData(prev => ({
        ...prev,
        installments: updatedInstallments
      }));
    }
  }, [formData.base_price, formData.discount_percentage, formData.tax_percentage, formData.commission_percentage, formData.payment_plan_type, cashPolicy]);

  // Load booth data directly from Booths page using boothService
  const loadBooths = async()=>{setLoadingBooths(true);try{const rows=await boothService.getAll();setBooths(rows.filter(b=>b.status==='Available'));}catch(error){toast({title:'Booths unavailable',description:(error as Error).message,variant:'destructive'});}finally{setLoadingBooths(false);}};

  // Load sponsorship data
  const loadSponsorships = async()=>{setLoadingSponsorships(true);try{const rows=await apiAll('sponsorship_packages');setSponsorships(rows.map(p=>({...p,id:p.id,package_name:p.name,package_tier:p.tier,price_egp:p.price,price:p.price,base_price:p.price,total_price:p.price,description:p.description||''})) as any);}catch(error){toast({title:'Packages unavailable',description:(error as Error).message,variant:'destructive'});}finally{setLoadingSponsorships(false);}};

  // Handle deal type change
  const handleDealTypeChange = (dealType: string) => {
    setFormData(prev => ({
      ...prev,
      deal_type: dealType,
      package_id: '',
      base_price: ''
    }));

    // Clear previous data
    setBooths([]);
    setSponsorships([]);

    // Auto-load appropriate data based on deal type
    if (dealType === 'booth') {
      loadBooths(); // Load all available booths, filter by exhibition later
    } else if (dealType === 'sponsorship' || dealType === 'sector_sponsor') {
      loadSponsorships();
    }
  };

  // Handle package selection (booth or sponsorship)
  const handlePackageSelect = (packageId: string) => {
    setFormData(prev => ({ ...prev, package_id: packageId }));

    if (formData.deal_type === 'booth') {
      const selectedBooth = booths.find(b => b.id === packageId);
      if (selectedBooth) {
        // Use total_price if available, otherwise calculate from base_price
        const totalPrice = selectedBooth.total_price || selectedBooth.base_price || 0;
        setFormData(prev => ({
          ...prev,
          exhibition_id: selectedBooth.exhibition_id||'',
          base_price: totalPrice.toString(),
          description: `${selectedBooth.booth_code || selectedBooth.booth_number} - ${selectedBooth.size_sqm}sqm - ${selectedBooth.booth_type || 'Standard'}`
        }));
      }
    } else if (formData.deal_type === 'sponsorship' || formData.deal_type === 'sector_sponsor') {
      const selectedSponsorship = sponsorships.find(s => s.id === packageId);
      if (selectedSponsorship) {
        setFormData(prev => ({
          ...prev,
          exhibition_id: selectedSponsorship.exhibition_id,
          base_price: selectedSponsorship.base_price?.toString()||'',
          description: `${selectedSponsorship.package_name} - ${selectedSponsorship.package_tier}`
        }));
      }
    }
  };

  // Handle client selection
  const handleClientSelect = (clientId: string) => {
    setFormData(prev => ({ ...prev, client_id: clientId }));
  };

  // Handle exhibition selection
  const handleExhibitionSelect = (exhibitionId: string) => {
    const actualId = exhibitionId === 'none' ? '' : exhibitionId;
    setFormData(prev=>({...prev,exhibition_id:actualId,package_id:'',base_price:''}));
  };

  useEffect(()=>{
    if(!isOpen)return;
    const event=query.get('exhibition')||'',booth=query.get('booth')||'',client=query.get('client')||'';
    if(!event&&!client&&!booth)return;
    setFormData(prev=>({...prev,client_id:client,exhibition_id:event,deal_type:event?'booth':'',package_id:'',base_price:''}));
    if(event)void loadBooths();
  },[isOpen]);
  const pendingBooth=React.useRef('');
  useEffect(()=>{
    const id=query.get('booth');
    if(!isOpen){pendingBooth.current='';return;}
    if(id&&pendingBooth.current!==id&&formData.deal_type==='booth'&&booths.some(b=>b.id===id)){
      pendingBooth.current=id;
      handlePackageSelect(id);
    }
  },[isOpen,boothOptions,formData.deal_type,formData.exhibition_id]);

  // Add installment
  const addInstallment = () => {
    setFormData(prev => ({
      ...prev,
      installments: [
        ...prev.installments,
        { percentage: '0', amount: '0', due_date: '', description: '' }
      ]
    }));
  };

  // Remove installment
  const removeInstallment = (index: number) => {
    setFormData(prev => ({
      ...prev,
      installments: prev.installments.filter((_, i) => i !== index)
    }));
  };

  // Update installment
  const updateInstallment = (index: number, field: keyof Installment, value: string) => {
    setFormData(prev => {
      const updatedInstallments = [...prev.installments];
      updatedInstallments[index] = { ...updatedInstallments[index], [field]: value };

      // If percentage changed, recalculate amount
      if (field === 'percentage') {
        const totalAmount = parseFloat(prev.total_amount) || 0;
        const percentage = parseFloat(value) || 0;
        const calculatedAmount = ((totalAmount * percentage) / 100).toFixed(2);
        updatedInstallments[index].amount = calculatedAmount;
      }

      return { ...prev, installments: updatedInstallments };
    });
  };

  // Handle form submission
  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (cashPolicy === null) {
      toast({title:'Pricing policy unavailable',description:'Load the approved pricing policy before saving.',variant:'destructive'});
      return;
    }


    // Validation
    if (!formData.title.trim()) {
      toast({
        title: "Validation Error",
        description: "Please enter a deal title",
        variant: "destructive",
      });
      return;
    }

    if (!formData.client_id) {
      toast({
        title: "Validation Error",
        description: "Please select a client",
        variant: "destructive",
      });
      return;
    }

    if (!formData.deal_type) {
      toast({
        title: "Validation Error",
        description: "Please select a deal type",
        variant: "destructive",
      });
      return;
    }

    setLoading(true);

    try {
      const dealValue = parseFloat(formData.total_amount) || parseFloat(formData.base_price) || 0;
      if(!userId)throw new Error('Sign in again before saving this deal.');
      const currentUserId=userId;
      const currentUserName=userName||userEmail||userId;
      const validExhibitionId=formData.exhibition_id;
      if (!exhibitions.some(e=>e.id===validExhibitionId)) throw new Error('Select an available exhibition.');
      if(!selectedPackage||selectedPackage.exhibition_id!==validExhibitionId||!selectedPackage.currency)
        throw new Error('Select an available booth or sponsorship package for this exhibition.');

      const dealData = {
        title: formData.title.trim(),
        description: formData.description?.trim() || null,
        client_id: formData.client_id,
        exhibition_id: validExhibitionId, // Use validated exhibition_id
        deal_type: formData.deal_type,
        currency: selectedPackage.currency,
        package_id: formData.package_id || null,
        deal_value: dealValue,
        base_price: parseFloat(formData.base_price) || 0,
        discount_percentage: parseFloat(formData.discount_percentage) || 0,
        discount_amount: parseFloat(formData.discount_amount) || 0,
        tax_percentage: parseFloat(formData.tax_percentage) || 0,
        tax_amount: parseFloat(formData.tax_amount) || 0,
        commission_percentage: parseFloat(formData.commission_percentage) || 0,
        commission_amount: parseFloat(formData.commission_amount) || 0,
        total_amount: parseFloat(formData.total_amount) || 0,
        payment_plan_type: formData.payment_plan_type,
        payment_method: formData.payment_method,
        installments: JSON.stringify(formData.installments),
        status: 'Lead Created',
        stage: 'lead_created',
        priority: 'Medium',
        probability: 10,
        created_by: currentUserId,
        created_by_name: currentUserName,
        assigned_to: currentUserId,
        assigned_to_name: currentUserName,
        notes: formData.notes?.trim() || null,
        terms_conditions: formData.terms_conditions?.trim() || null,
        special_requirements: formData.special_requirements?.trim() || null
      };

      // Validate required fields
      if (!dealData.title || !dealData.client_id || !dealData.deal_type) {
        throw new Error('Missing required fields: title, client_id, or deal_type');
      }

      if (!dealData.deal_value || dealData.deal_value <= 0) {
        throw new Error('Deal value must be greater than 0');
      }

      // Validate client_id exists to prevent foreign key errors
      const clientExists = clients.some(client => client.id === dealData.client_id);
      if (!clientExists) {
        throw new Error(`Invalid client_id: ${dealData.client_id}. Client not found.`);
      }

      await dealService.create(dealData);

      toast({
        title: "Deal Created Successfully!",
        description: `"${formData.title}" has been created as a ${DEAL_TYPES.find(dt => dt.value === formData.deal_type)?.label}`,
      });

      // Reset form
      setFormData({
        title: '',
        description: '',
        client_id: '',
        exhibition_id: '',
        deal_type: '',
        package_id: '',
        base_price: '',
        discount_percentage: '',
        discount_amount: '',
        tax_percentage: '14',
        tax_amount: '',
        commission_percentage: '5',
        commission_amount: '',
        total_amount: '',
        payment_plan_type: 'full_payment',
        payment_method: 'bank_transfer',
        installments: [
          { percentage: '30', amount: '', due_date: '', description: 'Initial Payment' },
          { percentage: '40', amount: '', due_date: '', description: 'Second Payment' },
          { percentage: '30', amount: '', due_date: '', description: 'Final Payment' }
        ],
        notes: '',
        terms_conditions: '',
        special_requirements: ''
      });

      setActiveTab('basic');
      setLoading(false);
      onSuccess();
      onClose();

    } catch (error: any) {
      toast({
        title: "Deal Creation Failed",
        description: `Error: ${error?.message || 'Unknown error'}`,
        variant: "destructive",
      });

      setLoading(false);
    }
  };

  const handleClose = () => {
    if (!loading) {
      onClose();
    }
  };

  const selectedClient = clients.find(c => c.id === formData.client_id);
  const selectedExhibition = exhibitions.find(e => e.id === formData.exhibition_id);

  return (
    <Dialog open={isOpen} onOpenChange={handleClose}>
      <DialogContent className="max-w-6xl max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Create New Deal</DialogTitle>
          {/* User Info Bar */}
          <div className="flex items-center space-x-2 text-sm text-gray-600 bg-gray-50 p-2 rounded">
            <User className="h-4 w-4" />
            <span>Created by: {userName || userEmail || 'Signed-in user'}</span>
          </div>
        </DialogHeader>

        <form onSubmit={handleSubmit}>
          <Tabs value={activeTab} onValueChange={setActiveTab}>
            <TabsList className="grid w-full grid-cols-4">
              <TabsTrigger value="basic">
                <Briefcase className="h-4 w-4 mr-2" />
                Basic Info
              </TabsTrigger>
              <TabsTrigger value="financial">
                <DollarSign className="h-4 w-4 mr-2" />
                Financial
              </TabsTrigger>
              <TabsTrigger value="payment">
                <CreditCard className="h-4 w-4 mr-2" />
                Payment Plan
              </TabsTrigger>
              <TabsTrigger value="additional">
                <Target className="h-4 w-4 mr-2" />
                Additional
              </TabsTrigger>
            </TabsList>

            <div className="mt-6">
              {/* Basic Information Tab */}
              <TabsContent value="basic" className="space-y-6">
                <Card>
                  <CardHeader>
                    <CardTitle>Deal Information</CardTitle>
                  </CardHeader>
                  <CardContent className="space-y-4">
                    {/* Deal Title */}
                    <div>
                      <Label htmlFor="title">
                        Deal Title *
                      </Label>
                      <Input
                        id="title"
                        value={formData.title}
                        onChange={(e) => setFormData(prev => ({ ...prev, title: e.target.value }))}
                        placeholder="Enter a descriptive deal title"
                        className="border-[#E4E7EC] focus:border-[#2BB0E6]"
                        required
                      />
                    </div>

                    {/* Deal Type */}
                    <div>
                      <Label>
                        Deal Type *
                      </Label>
                      <div className="grid grid-cols-2 md:grid-cols-4 gap-3 mt-2">
                        {DEAL_TYPES.map((type) => (
                          <div
                            key={type.value}
                            onClick={() => handleDealTypeChange(type.value)}
                            className={`p-3 border-2 rounded-lg cursor-pointer transition-all ${
                              formData.deal_type === type.value
                                ? 'border-[#2BB0E6] bg-blue-50'
                                : 'border-[#E4E7EC] bg-white hover:border-[#2BB0E6]'
                            }`}
                          >
                            <div className="font-medium text-sm">{type.label}</div>
                          </div>
                        ))}
                      </div>
                    </div>

                    {/* Package Selection - Dynamic based on Deal Type */}
                    {formData.deal_type && (
                      <div>
                        <Label>
                          {formData.deal_type === 'booth' ? 'Select Booth' : 'Select Package'} *
                        </Label>
                        {/* Load Data Buttons */}
                        {formData.deal_type === 'booth' && booths.length === 0 && (
                          <div className="mt-2 p-4 bg-blue-50 border border-blue-200 rounded-lg">
                            <div className="flex items-center justify-between">
                              <div>
                                <h4 className="font-medium text-blue-900">Import Booth Data</h4>
                                <p className="text-sm text-blue-700">Load booths directly from Booths page</p>
                              </div>
                              <Button
                                type="button"
                                onClick={() => {
                                  loadBooths(); // Use the updated loadBooths function
                                }}
                                disabled={loadingBooths}
                                variant="outline"
                                size="sm"
                                className="bg-blue-50 border-blue-200 text-blue-700 hover:bg-blue-100"
                              >
                                {loadingBooths ? (
                                  <>
                                    <Loader2 className="h-4 w-4 mr-2 animate-spin" />
                                    Loading...
                                  </>
                                ) : (
                                  <>
                                    <Download className="h-4 w-4 mr-2" />
                                    Load Booths
                                  </>
                                )}
                              </Button>
                            </div>
                          </div>
                        )}

                        {(formData.deal_type === 'sponsorship' || formData.deal_type === 'sector_sponsor') && sponsorships.length === 0 && (
                          <div className="mt-2 p-4 bg-green-50 border border-green-200 rounded-lg">
                            <div className="flex items-center justify-between">
                              <div>
                                <h4 className="font-medium text-green-900">Load Sponsorship Packages</h4>
                                <p className="text-sm text-green-700">Click to load available sponsorship packages</p>
                              </div>
                              <Button
                                type="button"
                                onClick={loadSponsorships}
                                disabled={loadingSponsorships}
                                variant="outline"
                                size="sm"
                              >
                                {loadingSponsorships ? (
                                  <>
                                    <Loader2 className="h-4 w-4 mr-2 animate-spin" />
                                    Loading...
                                  </>
                                ) : (
                                  <>
                                    <Download className="h-4 w-4 mr-2" />
                                    Load Packages
                                  </>
                                )}
                              </Button>
                            </div>
                          </div>
                        )}

                        <Select value={formData.package_id} onValueChange={handlePackageSelect}>
                          <SelectTrigger className="mt-2">
                            <SelectValue placeholder={
                              formData.deal_type === 'booth'
                                ? (booths.length > 0 ? "Select a booth" : "Load booths first")
                                : (sponsorships.length > 0 ? "Select a package" : "Load packages first")
                            } />
                          </SelectTrigger>
                          <SelectContent>
                            {formData.deal_type === 'booth' && booths.map((booth) => (
                              <SelectItem key={booth.id} value={booth.id}>
                                <div className="flex items-center justify-between w-full">
                                  <div>
                                    <div className="font-medium">{booth.booth_code || booth.booth_number}</div>
                                    <div className="text-xs text-muted-foreground">
                                      {booth.size_sqm}sqm • {booth.booth_type || 'Standard'} • {moneyLabel(booth.total_price ?? booth.base_price,booth.currency)}
                                    </div>
                                  </div>
                                </div>
                              </SelectItem>
                            ))}

                            {(formData.deal_type === 'sponsorship' || formData.deal_type === 'sector_sponsor') && sponsorships.map((sponsorship) => (
                              <SelectItem key={sponsorship.id} value={sponsorship.id}>
                                <div className="flex items-center justify-between w-full">
                                  <div>
                                    <div className="font-medium">{sponsorship.package_name}</div>
                                    <div className="text-xs text-muted-foreground">
                                      {sponsorship.package_tier} • {moneyLabel(sponsorship.base_price,sponsorship.currency)}
                                    </div>
                                  </div>
                                </div>
                              </SelectItem>
                            ))}
                          </SelectContent>
                        </Select>
                      </div>
                    )}

                    {/* Client Selection */}
                    <div>
                      <Label>
                        Client *
                      </Label>
                      <Select value={formData.client_id} onValueChange={handleClientSelect}>
                        <SelectTrigger>
                          <SelectValue placeholder="Select a client" />
                        </SelectTrigger>
                        <SelectContent>
                          {clients.map((client) => (
                            <SelectItem key={client.id} value={client.id}>
                              <div className="flex items-center justify-between w-full">
                                <div>
                                  <div className="font-medium">{client.name}</div>
                                  <div className="text-xs text-muted-foreground">{client.email}</div>
                                </div>
                              </div>
                            </SelectItem>
                          ))}
                        </SelectContent>
                      </Select>
                    </div>

                    {/* Exhibition Selection */}
                    <div>
                      <Label>
                        Exhibition *
                      </Label>
                      <Select value={formData.exhibition_id || 'none'} onValueChange={handleExhibitionSelect}>
                        <SelectTrigger>
                          <SelectValue placeholder="Select an exhibition" />
                        </SelectTrigger>
                        <SelectContent>
                          <SelectItem value="none">Choose an exhibition</SelectItem>
                          {exhibitions.map((exhibition) => (
                            <SelectItem key={exhibition.id} value={exhibition.id}>
                              <div className="flex items-center justify-between w-full">
                                <div>
                                  <div className="font-medium">{exhibition.name}</div>
                                  <div className="text-xs text-muted-foreground">{exhibition.start_date} - {exhibition.end_date}</div>
                                </div>
                              </div>
                            </SelectItem>
                          ))}
                        </SelectContent>
                      </Select>
                    </div>

                    {/* Description */}
                    <div>
                      <Label>
                        Description
                      </Label>
                      <Textarea
                        value={formData.description}
                        onChange={(e) => setFormData(prev => ({ ...prev, description: e.target.value }))}
                        placeholder="Enter a detailed description of the deal"
                        rows={3}
                        className="border-[#E4E7EC] focus:border-[#2BB0E6] bg-white"
                      />
                    </div>
                  </CardContent>
                </Card>
              </TabsContent>

              {/* Financial Tab */}
              <TabsContent value="financial" className="space-y-6">
                <Card>
                  <CardHeader>
                    <CardTitle>Financial Details</CardTitle>
                  </CardHeader>
                  <CardContent className="space-y-4">
                    {/* Base Price */}
                    <div>
                      <Label>
                        Base Price *
                      </Label>
                      <div className="relative">
                        <DollarSign className="absolute left-3 top-1/2 transform -translate-y-1/2 h-4 w-4 text-gray-400" />
                        <Input
                          type="number"
                          value={formData.base_price}
                          onChange={(e) => setFormData(prev => ({ ...prev, base_price: e.target.value }))}
                          placeholder="0.00"
                          className="pl-10 border-[#E4E7EC] focus:border-[#2BB0E6] bg-white"
                          required
                        />
                      </div>
                    </div>

                    {/* Discount and Tax */}
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                      <div>
                        <Label>
                          Discount (%)
                        </Label>
                        <div className="relative">
                          <Percent className="absolute left-3 top-1/2 transform -translate-y-1/2 h-4 w-4 text-gray-400" />
                          <Input
                            type="number"
                            value={formData.discount_percentage}
                            onChange={(e) => setFormData(prev => ({ ...prev, discount_percentage: e.target.value }))}
                            placeholder="0"
                            className="pl-10 border-[#E4E7EC] focus:border-[#2BB0E6] bg-white"
                          />
                        </div>
                      </div>
                      <div>
                        <Label>
                          Discount Amount
                        </Label>
                        <Input
                          value={formData.discount_amount}
                          readOnly
                          className="bg-gray-50"
                        />
                      </div>
                    </div>

                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                      <div>
                        <Label>
                          Tax (%)
                        </Label>
                        <div className="relative">
                          <Percent className="absolute left-3 top-1/2 transform -translate-y-1/2 h-4 w-4 text-gray-400" />
                          <Input
                            type="number"
                            value={formData.tax_percentage}
                            onChange={(e) => setFormData(prev => ({ ...prev, tax_percentage: e.target.value }))}
                            placeholder="14"
                            className="pl-10 border-[#E4E7EC] focus:border-[#2BB0E6] bg-white"
                          />
                        </div>
                      </div>
                      <div>
                        <Label>
                          Tax Amount
                        </Label>
                        <Input
                          value={formData.tax_amount}
                          readOnly
                          className="bg-gray-50"
                        />
                      </div>
                    </div>

                    {/* Commission */}
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                      <div>
                        <Label>
                          Commission (%)
                        </Label>
                        <div className="relative">
                          <Percent className="absolute left-3 top-1/2 transform -translate-y-1/2 h-4 w-4 text-gray-400" />
                          <Input
                            type="number"
                            value={formData.commission_percentage}
                            onChange={(e) => setFormData(prev => ({ ...prev, commission_percentage: e.target.value }))}
                            placeholder="5"
                            className="pl-10 border-[#E4E7EC] focus:border-[#2BB0E6] bg-white"
                          />
                        </div>
                      </div>
                      <div>
                        <Label>
                          Commission Amount
                        </Label>
                        <Input
                          value={formData.commission_amount}
                          readOnly
                          className="bg-gray-50"
                        />
                      </div>
                    </div>

                    {/* Total Amount */}
                    <div>
                      <Label>
                        Total Amount
                      </Label>
                      <Input
                        value={formData.total_amount}
                        readOnly
                        className="bg-gray-50 font-semibold text-lg"
                      />
                    </div>
                  </CardContent>
                </Card>
              </TabsContent>

              {/* Payment Plan Tab */}
              <TabsContent value="payment" className="space-y-6">
                <Card>
                  <CardHeader>
                    <CardTitle>Payment Plan</CardTitle>
                  </CardHeader>
                  <CardContent className="space-y-4">
                    {/* Payment Plan Type */}
                    <div>
                      <Label>Payment Plan Type</Label>
                      <div className="grid grid-cols-1 md:grid-cols-2 gap-3 mt-2">
                        <div
                          onClick={() => setFormData(prev => ({ ...prev, payment_plan_type: 'full_payment' }))}
                          className={`p-3 border-2 rounded-lg cursor-pointer transition-all ${
                            formData.payment_plan_type === 'full_payment'
                              ? 'border-[#2BB0E6] bg-blue-50'
                              : 'border-[#E4E7EC] bg-white hover:border-[#2BB0E6]'
                          }`}
                        >
                          <div className="font-medium">Full Payment</div>
                          <div className="text-sm text-gray-600">Pay entire amount upfront</div>
                        </div>
                        <div
                          onClick={() => setFormData(prev => ({ ...prev, payment_plan_type: 'installments' }))}
                          className={`p-3 border-2 rounded-lg cursor-pointer transition-all ${
                            formData.payment_plan_type === 'installments'
                              ? 'border-[#2BB0E6] bg-blue-50'
                              : 'border-[#E4E7EC] bg-white hover:border-[#2BB0E6]'
                          }`}
                        >
                          <div className="font-medium">Installments</div>
                          <div className="text-sm text-gray-600">Split into multiple payments</div>
                        </div>
                      </div>
                    </div>

                    {/* Payment Method */}
                    <div>
                      <Label>Payment Method</Label>
                      <div className="grid grid-cols-2 md:grid-cols-4 gap-3 mt-2">
                        {PAYMENT_METHODS.map((method) => (
                          <div
                            key={method.value}
                            onClick={() => setFormData(prev => ({ ...prev, payment_method: method.value }))}
                            className={`p-3 border-2 rounded-lg cursor-pointer transition-all ${
                              formData.payment_method === method.value
                                ? 'border-[#2BB0E6] bg-blue-50'
                                : 'border-[#E4E7EC] bg-white hover:border-[#2BB0E6]'
                            }`}
                          >
                            <div className="font-medium text-sm">{method.label}</div>
                          </div>
                        ))}
                      </div>
                    </div>

                    {/* Installments */}
                    {formData.payment_plan_type === 'installments' && (
                      <div>
                        <div className="flex items-center justify-between mb-4">
                          <Label>Payment Schedule</Label>
                          <Button type="button" onClick={addInstallment} variant="outline" size="sm">
                            <Plus className="h-4 w-4 mr-2" />
                            Add Payment
                          </Button>
                        </div>
                        <div className="space-y-4">
                          {formData.installments.map((installment, index) => (
                            <Card key={index}>
                              <CardHeader className="pb-2">
                                <div className="flex items-center justify-between">
                                  <CardTitle className="text-sm">Payment {index + 1}</CardTitle>
                                  {formData.installments.length > 1 && (
                                    <Button
                                      type="button"
                                      onClick={() => removeInstallment(index)}
                                      variant="ghost"
                                      size="sm"
                                      className="text-red-600 hover:text-red-700 hover:bg-red-50 h-6 w-6 p-0"
                                    >
                                      <X className="h-4 w-4" />
                                    </Button>
                                  )}
                                </div>
                              </CardHeader>
                              <CardContent className="grid grid-cols-2 md:grid-cols-4 gap-3">
                                <div>
                                  <Label>Percentage</Label>
                                  <Input
                                    type="number"
                                    value={installment.percentage}
                                    onChange={(e) => updateInstallment(index, 'percentage', e.target.value)}
                                    className="h-8 text-sm border-[#E4E7EC] bg-white"
                                  />
                                </div>
                                <div>
                                  <Label>Amount</Label>
                                  <Input
                                    value={installment.amount}
                                    onChange={(e) => updateInstallment(index, 'amount', e.target.value)}
                                    className="h-8 text-sm border-[#E4E7EC] bg-white"
                                  />
                                </div>
                                <div>
                                  <Label>Due Date</Label>
                                  <Input
                                    type="date"
                                    value={installment.due_date}
                                    onChange={(e) => updateInstallment(index, 'due_date', e.target.value)}
                                    className="h-8 text-sm border-[#E4E7EC] bg-white"
                                  />
                                </div>
                                <div>
                                  <Label>Description</Label>
                                  <Input
                                    value={installment.description}
                                    onChange={(e) => updateInstallment(index, 'description', e.target.value)}
                                    placeholder="Payment description"
                                    className="h-8 text-sm border-[#E4E7EC] bg-white"
                                  />
                                </div>
                              </CardContent>
                            </Card>
                          ))}
                        </div>
                      </div>
                    )}
                  </CardContent>
                </Card>
              </TabsContent>

              {/* Additional Tab */}
              <TabsContent value="additional" className="space-y-6">
                <Card>
                  <CardHeader>
                    <CardTitle>Additional Information</CardTitle>
                  </CardHeader>
                  <CardContent className="space-y-4">
                    {/* Notes */}
                    <div>
                      <Label>
                        Notes
                      </Label>
                      <Textarea
                        value={formData.notes}
                        onChange={(e) => setFormData(prev => ({ ...prev, notes: e.target.value }))}
                        placeholder="Add any additional notes or comments about this deal"
                        rows={3}
                        className="border-[#E4E7EC] focus:border-[#2BB0E6] bg-white"
                      />
                    </div>

                    {/* Terms & Conditions */}
                    <div>
                      <Label>
                        Terms & Conditions
                      </Label>
                      <Textarea
                        value={formData.terms_conditions}
                        onChange={(e) => setFormData(prev => ({ ...prev, terms_conditions: e.target.value }))}
                        placeholder="Enter specific terms and conditions for this deal"
                        rows={3}
                        className="border-[#E4E7EC] focus:border-[#2BB0E6] bg-white"
                      />
                    </div>

                    {/* Special Requirements */}
                    <div>
                      <Label>
                        Special Requirements
                      </Label>
                      <Textarea
                        value={formData.special_requirements}
                        onChange={(e) => setFormData(prev => ({ ...prev, special_requirements: e.target.value }))}
                        placeholder="Any special requirements, customizations, or client requests"
                        rows={3}
                        className="border-[#E4E7EC] focus:border-[#2BB0E6] bg-white"
                      />
                    </div>

                    {/* Deal Summary */}
                    <Card className="bg-gray-50">
                      <CardHeader>
                        <CardTitle className="text-sm">
                          Deal Summary
                        </CardTitle>
                      </CardHeader>
                      <CardContent>
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                          <div className="space-y-2">
                            <div>Title: {formData.title || 'Not specified'}</div>
                            <div>Client: {selectedClient?.name || 'Not selected'}</div>
                            <div>Type: {DEAL_TYPES.find(dt => dt.value === formData.deal_type)?.label || 'Not selected'}</div>
                            <div>Exhibition: {selectedExhibition?.name || 'None'}</div>
                          </div>
                          <div className="space-y-2">
                            <div>Value: {formData.total_amount ? formatAmount(parseFloat(formData.total_amount)) : 'Not calculated'}</div>
                            <div>Payment: {formData.payment_plan_type === 'full_payment' ? 'Full Payment' : `${formData.installments.length} Installments`}</div>
                            <div>Method: {PAYMENT_METHODS.find(pm => pm.value === formData.payment_method)?.label || 'Not selected'}</div>
                            <div>Created by: {userName || userEmail || 'Signed-in user'}</div>
                          </div>
                        </div>
                      </CardContent>
                    </Card>
                  </CardContent>
                </Card>
              </TabsContent>
            </div>

            {/* Action Bar - Always Visible */}
            <div className="flex items-center justify-between pt-6 border-t">
              <Button type="button" variant="outline" onClick={handleClose}>
                Cancel
              </Button>
              <div className="flex items-center space-x-2">
                {activeTab !== 'additional' && (
                  <Button
                    type="button"
                    onClick={() => {
                      const tabs = ['basic', 'financial', 'payment', 'additional'];
                      const currentIndex = tabs.indexOf(activeTab);
                      if (currentIndex < tabs.length - 1) {
                        setActiveTab(tabs[currentIndex + 1]);
                      }
                    }}
                    variant="outline"
                    className="border-[#E4E7EC] text-[#1C2434]"
                  >
                    Next
                    <ArrowRight className="h-4 w-4 ml-2" />
                  </Button>
                )}

                {/* CREATE DEAL BUTTON - ALWAYS VISIBLE */}
                <Button type="submit" disabled={loading || cashPolicy === null} className="crm-button-primary">
                  {loading ? (
                    <>
                      <Loader2 className="h-4 w-4 mr-2 animate-spin" />
                      Creating Deal...
                    </>
                  ) : (
                    'Create Deal'
                  )}
                </Button>
              </div>
            </div>
          </Tabs>
        </form>
      </DialogContent>
    </Dialog>
  );
};

export default CreateDealDialog;
